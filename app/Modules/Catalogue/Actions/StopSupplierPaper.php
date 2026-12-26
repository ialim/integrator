<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\CheckSupplierPaper;
use App\Modules\Catalogue\Papers\PaperEvidence;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Catalogue\Uploads\StagedUploads;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * "Stop" on a paper being sent or checked: the person lets go of their own
 * upload at once, and nothing on file changes. Someone else's reads as not
 * found. "Dismiss" on one that was refused or could not be checked is the
 * same, for anyone who may add papers, since it is finished with. A version
 * on file stays. One already gone is no change. Storage is cleared once this
 * commits. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_SUPPLIERS)]
final class StopSupplierPaper extends SupplierPaperAction
{
    public const AUDIT_STOPPED = 'catalogue.supplier_paper_stopped';

    public const AUDIT_DISMISSED = 'catalogue.supplier_paper_dismissed';

    public function __construct(
        private readonly Uploads $uploads,
        private readonly StagedUploads $staged,
        private readonly DiscardUpload $discard,
        private readonly ClearUpload $clear,
        private readonly PaperEvidence $evidence,
    ) {}

    /**
     * @return bool whether the upload was let go of now
     *
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Supplier does not exist, or the upload is someone else's or another Supplier's
     */
    public function handle(Model $actor, string $supplierId, string $paperId): bool
    {
        $uploadId = $this->transaction(function () use ($actor, $supplierId, $paperId): ?string {
            $supplier = $this->lockSupplier($actor, $supplierId);
            $paper = Str::isUuid($paperId) ? SupplierPaper::query()->find(Str::lower($paperId)) : null;

            if ($paper === null) {
                return null;
            }

            if ($paper->supplier_id !== $supplier->id) {
                throw new ModelNotFoundException;
            }

            if ($paper->status !== SupplierPaperStatus::Incoming) {
                return null;
            }

            $owner = Actor::staff((string) $actor->getKey());
            $status = $this->uploads->find($paper->upload_id)?->status;

            if (in_array($status, [UploadStatus::Refused, UploadStatus::Unchecked], true)) {
                app(LockUpload::class)->handle($paper->upload_id);
                $this->letGo($this->discard, $owner, self::AUDIT_DISMISSED, $supplier, $paper);
            } elseif ($this->staged->lockToStop($paper->upload_id, $owner)) {
                $this->letGo($this->discard, $owner, self::AUDIT_STOPPED, $supplier, $paper);
            } else {
                return null;
            }

            return $paper->upload_id;
        });

        if ($uploadId === null) {
            return false;
        }

        try {
            $this->evidence->takeBackUnlessOnFile($uploadId);
            $this->clear->handle($uploadId);
        } catch (ProviderFailure) {
            // The check finds the upload let go of, and takes back what it stored; after its last try, the
            // hourly clean-up does.
            CheckSupplierPaper::dispatch($uploadId)->afterCommit();
        }

        return true;
    }
}
