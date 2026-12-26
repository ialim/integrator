<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Images\CheckProductPhoto;
use App\Modules\Catalogue\Images\PhotoRefused;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Catalogue\Uploads\StagedUploads;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Actions\CompleteUpload;
use App\Modules\Shared\Actions\SettleUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The person who started a photo's upload finishes it (AD-14). The parts are
 * read from storage, never from the browser; storage puts them together,
 * outside any transaction; then the upload moves to checking and its check
 * is queued once that commits. Parts adding up to more than the limit are
 * refused at once, unassembled. Asking again answers how it stands.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class CompleteProductImage extends ProductImageAction
{
    public const NOT_ARRIVED = 'The photo did not arrive. Try again.';

    public const NOW_ACTIVE = 'The Product went live while this photo was being sent, so adding it needs a reason. Remove it and add it again.';

    public function __construct(
        private readonly Uploads $uploads,
        private readonly StagedUploads $staged,
        private readonly CompleteUpload $complete,
        private readonly SettleUpload $settle,
        private readonly ClearUpload $clear,
    ) {}

    /**
     * @throws InvalidProductDetails when no part is in storage, or the Product now needs a reason
     * @throws TransitionRefused when the Product is discontinued
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the photo does not exist, or the upload is someone else's
     * @throws ProviderFailure when storage gives no answer; asking again tries again
     */
    public function handle(Model $actor, string $productId, string $photoId): UploadStatus
    {
        $upload = $this->transaction(fn (): UploadRecord => $this->find($actor, $productId, $photoId)[1]);

        if ($upload->status !== UploadStatus::Uploading) {
            return $upload->status;
        }

        [$size, $tooBig] = $this->staged->gather($upload, self::MAX_BYTES) ?? throw new InvalidProductDetails(self::FIELD, self::NOT_ARRIVED);

        try {
            $settled = $this->transaction(function () use ($actor, $productId, $photoId, $size, $tooBig): UploadStatus {
                [$image, $upload] = $this->find($actor, $productId, $photoId);

                // Another request completed it meanwhile.
                if ($upload->status !== UploadStatus::Uploading) {
                    return $upload->status;
                }

                app(LockUpload::class)->handle($upload->id);
                $status = $this->complete->handle($upload->id, $size)->status;

                if (! $tooBig) {
                    return $status;
                }

                $status = $this->settle->handle($upload->id, UploadStatus::REFUSE, PhotoRefused::TOO_BIG)->status;
                $this->auditPhoto(Actor::system(), SettleProductImage::AUDIT_REFUSED, Product::query()->findOrFail($image->product_id), $image, PhotoRefused::TOO_BIG);

                return $status;
            });
        } catch (ModelNotFoundException $e) {
            // Removed while storage put it together: nothing of it stays behind.
            $this->clear->handle($upload->id);

            throw $e;
        }

        if ($settled === UploadStatus::Checking) {
            CheckProductPhoto::dispatch($upload->id)->afterCommit();
        } else {
            $this->clear->handle($upload->id);
        }

        return $this->uploads->find($upload->id)->status ?? $settled;
    }

    /**
     * @return array{0: ProductImage, 1: UploadRecord}
     */
    private function find(Model $actor, string $productId, string $photoId): array
    {
        $product = $this->lockProduct($actor, $productId);
        $image = self::photo($product, $photoId);
        $upload = $this->uploads->find($image->upload_id);

        if ($upload === null || $upload->discarded || ! $upload->isOwnedBy(Actor::staff((string) $actor->getKey()))) {
            throw new ModelNotFoundException;
        }

        if ($upload->status === UploadStatus::Uploading && $product->status === ProductStatus::Active && $image->add_reason === null) {
            throw new InvalidProductDetails('reason', self::NOW_ACTIVE);
        }

        return [$image, $upload];
    }
}
