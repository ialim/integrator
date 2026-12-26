<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Locks\LockSupplier;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\CheckedPaper;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Shared\Actions\SettleUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use LogicException;

/**
 * The queued check's verdict on a paper, recorded under the Supplier's and
 * the upload's locks. When it passed, in one transaction: it takes the
 * paper's next version number and is Current, and the version that was is
 * Replaced, by whoever added this one. When two versions pass together, the
 * later to get here is Current. Refused or unchecked, nothing on file
 * changes. A paper stopped meanwhile, or already settled, is left as it is.
 * Audited, as the system.
 */
#[NeedsNoCapability('Run by the queued check of a paper a staff member added through an Action that checked them')]
final class SettleSupplierPaper extends SupplierPaperAction
{
    public const AUDIT_FILED = 'catalogue.supplier_paper_filed';

    public const AUDIT_REFUSED = 'catalogue.supplier_paper_refused';

    public const AUDIT_UNCHECKED = 'catalogue.supplier_paper_unchecked';

    public function __construct(private readonly Clock $clock, private readonly Uploads $uploads, private readonly SettleUpload $settle) {}

    /**
     * @param  string  $move  UploadStatus::PROMOTE (with what was stored), REFUSE (with its sentence) or GIVE_UP
     * @return bool whether this call settled it
     */
    public function handle(string $uploadId, string $move, ?string $refusal = null, ?CheckedPaper $checked = null): bool
    {
        return $this->transaction(function () use ($uploadId, $move, $refusal, $checked): bool {
            $found = SupplierPaper::query()->where('upload_id', $uploadId)->first();

            if ($found === null) {
                return false;
            }

            app(LockSupplier::class)->handle($found->supplier_id);
            app(LockUpload::class)->handle($uploadId);
            $paper = SupplierPaper::query()->find($found->id);
            $upload = $this->uploads->find($uploadId);

            if ($paper === null || $upload === null || $upload->discarded || $upload->status !== UploadStatus::Checking) {
                return false;
            }

            $supplier = Supplier::query()->findOrFail($paper->supplier_id);
            $this->settle->handle($uploadId, $move, $refusal);

            if ($move === UploadStatus::PROMOTE) {
                $this->file($supplier, $paper, $checked ?? throw new LogicException('A paper that passed its checks is in storage.'));
            } else {
                $this->auditPaper(
                    Actor::system(),
                    $move === UploadStatus::REFUSE ? self::AUDIT_REFUSED : self::AUDIT_UNCHECKED,
                    $supplier,
                    $paper,
                    $refusal === null ? [] : ['reason' => $refusal],
                );
            }

            return true;
        });
    }

    private function file(Supplier $supplier, SupplierPaper $paper, CheckedPaper $checked): void
    {
        $now = $this->clock->now();
        $versions = fn () => SupplierPaper::query()->where('supplier_id', $supplier->id)->where('type', $paper->type->value)->where('name_key', $paper->name_key);
        $before = $versions()->where('status', SupplierPaperStatus::Current->value)->first();

        // First, so there is never a second Current version.
        if ($before !== null) {
            $this->move($before, 'status', SupplierPaperStatus::REPLACE);
            $before->forceFill(['replaced_by' => $paper->added_by, 'replaced_at' => $now])->save();
        }

        $this->move($paper, 'status', SupplierPaperStatus::PROMOTE);
        $paper->forceFill([
            'version' => (int) $versions()->max('version') + 1,
            'sha256' => $checked->sha256,
            'bytes' => $checked->bytes,
            'content_type' => $checked->contentType,
            'filed_at' => $now,
        ])->save();

        $this->auditPaper(Actor::system(), self::AUDIT_FILED, $supplier, $paper, [
            'version' => $paper->version,
            ...($before === null ? [] : ['replaced_version' => $before->version]),
        ]);
    }
}
