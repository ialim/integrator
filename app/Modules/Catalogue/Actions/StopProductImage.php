<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * "Stop sending", or "Dismiss" on a photo that failed to send: the person
 * lets go of their own photo at once, while it is being sent or checked. It
 * was never shown, so no reason is asked for, even on an active Product,
 * and a discontinued one still takes it. Its place in the 8 is free again.
 * A photo already ready, refused or unchecked stays, for Remove; one already
 * gone is no change. Storage is cleared once this commits. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class StopProductImage extends ProductImageAction
{
    public const AUDIT_ACTION = 'catalogue.product_photo_stopped';

    public function __construct(private readonly Uploads $uploads, private readonly DiscardUpload $discard, private readonly ClearUpload $clear) {}

    /**
     * @return bool whether the photo was let go of now
     *
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist, or the photo is someone else's
     */
    public function handle(Model $actor, string $productId, string $photoId): bool
    {
        $uploadId = $this->transaction(function () use ($actor, $productId, $photoId): ?string {
            $product = $this->lockProduct($actor, $productId, evenDiscontinued: true);
            $image = Str::isUuid($photoId) ? ProductImage::query()->where('product_id', $product->id)->find(Str::lower($photoId)) : null;

            if ($image === null) {
                return null;
            }

            app(LockUpload::class)->handle($image->upload_id);
            $owner = Actor::staff((string) $actor->getKey());
            $upload = $this->uploads->find($image->upload_id);

            if ($upload === null || ! $upload->isOwnedBy($owner)) {
                throw new ModelNotFoundException;
            }

            if ($upload->discarded || ! in_array($upload->status, [UploadStatus::Uploading, UploadStatus::Checking], true)) {
                return null;
            }

            $this->letGo($this->discard, $owner, self::AUDIT_ACTION, $product, $image, null);

            return $image->upload_id;
        });

        if ($uploadId === null) {
            return false;
        }

        $this->clear->handle($uploadId);

        return true;
    }
}
