<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Operations or an Admin removes a photo, whatever its state (FR-12). An
 * active Product's needs a reason. Its upload is let go of, so a check still
 * running promotes nothing, and what is in quarantine is cleared once this
 * commits. When it was the main photo, the next one is. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class RemoveProductImage extends ProductImageAction
{
    public const AUDIT_ACTION = 'catalogue.product_photo_removed';

    public const REASON_NEEDED = 'Give a reason for removing a photo from an active Product. It is kept on record with the change and shown in History.';

    public function __construct(private readonly DiscardUpload $discard, private readonly ClearUpload $clear) {}

    /**
     * @throws InvalidProductDetails when the reason is missing
     * @throws TransitionRefused when the Product is discontinued
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product or the photo does not exist
     */
    public function handle(Model $actor, string $productId, string $photoId, ?string $reason = null): void
    {
        $uploadId = $this->transaction(function () use ($actor, $productId, $photoId, $reason): string {
            $product = $this->lockProduct($actor, $productId);
            $image = self::photo($product, $photoId);
            app(LockUpload::class)->handle($image->upload_id);
            $kept = self::photoReason($product, $reason, self::REASON_NEEDED);
            $this->letGo($this->discard, Actor::staff((string) $actor->getKey()), self::AUDIT_ACTION, $product, $image, $kept);

            return $image->upload_id;
        });

        $this->clear->handle($uploadId);
    }
}
