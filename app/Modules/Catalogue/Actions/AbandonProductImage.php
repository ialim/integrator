<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Shared\Actions\CleanUpUploads;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;

/**
 * Removes a photo whose upload was never completed, for the scheduled
 * clean-up, whatever the Product's state. The deadline and the state are
 * read again under lock. Audited, as the system.
 */
#[NeedsNoCapability('A system job: the scheduled clean-up of uploads; there is no staff actor')]
final class AbandonProductImage extends ProductImageAction
{
    public function __construct(private readonly Clock $clock, private readonly Uploads $uploads, private readonly DiscardUpload $discard) {}

    public function handle(string $uploadId): void
    {
        $this->transaction(function () use ($uploadId): void {
            $found = ProductImage::query()->where('upload_id', $uploadId)->first();

            if ($found === null) {
                return;
            }

            app(LockProduct::class)->handle($found->product_id);
            app(LockUpload::class)->handle($uploadId);
            $image = ProductImage::query()->find($found->id);
            $upload = $this->uploads->find($uploadId);

            if ($image === null || $upload === null || $upload->discarded || $upload->status !== UploadStatus::Uploading
                || $upload->startedAt > CleanUpUploads::abandonedSince($this->clock->now())) {
                return;
            }

            $image->delete();
            $this->discard->handle($uploadId);
            $this->auditPhoto(Actor::system(), RemoveProductImage::AUDIT_ACTION, Product::query()->findOrFail($image->product_id), $image, 'It was not sent within 24 hours.');
        });
    }
}
