<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\CheckSupplierPaper;
use App\Modules\Catalogue\Papers\PaperDates;
use App\Modules\Catalogue\Papers\PaperRefused;
use App\Modules\Catalogue\Uploads\StagedUploads;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Actions\CompleteUpload;
use App\Modules\Shared\Actions\SettleUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The person who started a paper's upload finishes it (AD-14). Storage puts
 * the parts together, outside any transaction; then the upload moves to
 * checking and its check is queued once that commits. Parts adding up to
 * more than the limit are refused at once, unassembled. Asking again answers
 * how it stands.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_SUPPLIERS)]
final class CompleteSupplierPaper extends SupplierPaperAction
{
    public const NOT_ARRIVED = 'The file did not arrive. Try again.';

    public function __construct(
        private readonly Clock $clock,
        private readonly Uploads $uploads,
        private readonly StagedUploads $staged,
        private readonly CompleteUpload $complete,
        private readonly SettleUpload $settle,
        private readonly ClearUpload $clear,
    ) {}

    /**
     * @throws InvalidPaperDetails when a part is not in storage, or the paper expired while it was sent
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the paper does not exist, or the upload is someone else's
     * @throws ProviderFailure when storage gives no answer; asking again tries again
     */
    public function handle(Model $actor, string $supplierId, string $paperId): UploadStatus
    {
        $upload = $this->transaction(fn (): UploadRecord => $this->find($actor, $supplierId, $paperId)[2]);

        if ($upload->status !== UploadStatus::Uploading) {
            return $upload->status;
        }

        [$size, $tooBig] = $this->staged->gather($upload, self::MAX_BYTES) ?? throw new InvalidPaperDetails([self::FIELD => self::NOT_ARRIVED]);

        try {
            $settled = $this->transaction(function () use ($actor, $supplierId, $paperId, $size, $tooBig): UploadStatus {
                [$supplier, $paper, $upload] = $this->find($actor, $supplierId, $paperId);

                // Another request completed it meanwhile.
                if ($upload->status !== UploadStatus::Uploading) {
                    return $upload->status;
                }

                app(LockUpload::class)->handle($upload->id);
                $status = $this->complete->handle($upload->id, $size)->status;

                if (! $tooBig) {
                    return $status;
                }

                $status = $this->settle->handle($upload->id, UploadStatus::REFUSE, PaperRefused::TOO_BIG)->status;
                $this->auditPaper(Actor::system(), SettleSupplierPaper::AUDIT_REFUSED, $supplier, $paper, ['reason' => PaperRefused::TOO_BIG]);

                return $status;
            });
        } catch (ModelNotFoundException $e) {
            // Stopped while storage put it together: nothing of it stays behind.
            $this->clear->handle($upload->id);

            throw $e;
        }

        if ($settled === UploadStatus::Checking) {
            CheckSupplierPaper::dispatch($upload->id)->afterCommit();
        } else {
            $this->clear->handle($upload->id);
        }

        return $this->uploads->find($upload->id)->status ?? $settled;
    }

    /**
     * @return array{0: Supplier, 1: SupplierPaper, 2: UploadRecord}
     */
    private function find(Model $actor, string $supplierId, string $paperId): array
    {
        $supplier = $this->lockSupplier($actor, $supplierId);
        $paper = self::paper($supplier, $paperId);
        $upload = $this->uploads->find($paper->upload_id);

        if ($upload === null || $upload->discarded || ! $upload->isOwnedBy(Actor::staff((string) $actor->getKey()))) {
            throw new ModelNotFoundException;
        }

        if ($upload->status === UploadStatus::Uploading && $paper->isExpired(PaperDates::current($this->clock))) {
            throw new InvalidPaperDetails(['expires_on' => AddSupplierPaper::EXPIRED]);
        }

        return [$supplier, $paper, $upload];
    }
}
