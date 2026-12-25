<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Operations or an Admin makes a ready photo the Product's main one, by
 * putting it before the rest (FR-12). An active Product's needs a reason.
 * Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class MakeMainProductImage extends ProductImageAction
{
    public const AUDIT_ACTION = 'catalogue.product_main_photo_changed';

    public const REASON_NEEDED = 'Give a reason for changing an active Product\'s main photo. It is kept on record with the change and shown in History.';

    public function __construct(private readonly Uploads $uploads) {}

    /**
     * @throws InvalidProductDetails when the reason is missing, the photo is not ready, or it is the main one already
     * @throws TransitionRefused when the Product is discontinued
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product or the photo does not exist
     */
    public function handle(Model $actor, string $productId, string $photoId, ?string $reason = null): void
    {
        $this->transaction(function () use ($actor, $productId, $photoId, $reason): void {
            $product = $this->lockProduct($actor, $productId);
            $image = self::photo($product, $photoId);

            if ($this->uploads->find($image->upload_id)?->status !== UploadStatus::Ready) {
                throw new InvalidProductDetails(self::FIELD, 'Only a photo that is ready can be the main photo.');
            }

            $before = self::mainOf($product);

            if ($before === $image->id) {
                throw new InvalidProductDetails(self::FIELD, 'This is the main photo already.');
            }

            $kept = self::photoReason($product, $reason, self::REASON_NEEDED);
            $first = (int) ProductImage::query()->where('product_id', $product->id)->min('position');
            $image->forceFill(['position' => $first - 1])->save();
            $this->auditPhoto(Actor::staff((string) $actor->getKey()), self::AUDIT_ACTION, $product, $image, $kept, ['main_photo' => ['from' => $before, 'to' => $image->id]]);
        });
    }
}
