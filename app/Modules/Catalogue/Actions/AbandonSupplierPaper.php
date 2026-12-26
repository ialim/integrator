<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Locks\LockSupplier;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Shared\Actions\CleanUpUploads;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;

/**
 * Lets go of a paper whose upload was never completed, for the scheduled
 * clean-up. The deadline and the state are read again under lock. Audited,
 * as the system.
 */
#[NeedsNoCapability('A system job: the scheduled clean-up of uploads; there is no staff actor')]
final class AbandonSupplierPaper extends SupplierPaperAction
{
    public function __construct(private readonly Clock $clock, private readonly Uploads $uploads, private readonly DiscardUpload $discard) {}

    public function handle(string $uploadId): void
    {
        $this->transaction(function () use ($uploadId): void {
            $found = SupplierPaper::query()->where('upload_id', $uploadId)->first();

            if ($found === null) {
                return;
            }

            app(LockSupplier::class)->handle($found->supplier_id);
            app(LockUpload::class)->handle($uploadId);
            $paper = SupplierPaper::query()->find($found->id);
            $upload = $this->uploads->find($uploadId);

            if ($paper === null || $upload === null || $upload->discarded || $upload->status !== UploadStatus::Uploading
                || $upload->startedAt > CleanUpUploads::abandonedSince($this->clock->now())) {
                return;
            }

            $this->letGo($this->discard, Actor::system(), StopSupplierPaper::AUDIT_STOPPED, Supplier::query()->findOrFail($paper->supplier_id), $paper, 'It was not sent within 24 hours.');
        });
    }
}
