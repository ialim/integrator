<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Actions\DiscardUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * What the photo Actions share (FR-12): the actor and then the Product
 * locked in the fixed order, with the upload after it; a discontinued
 * Product taking no changes; a reason on an active one; and the photo found
 * on its own Product only. Every change is audited on the Product, which
 * keeps it in the Product's History once the photo is gone; the file's name
 * is not in it.
 */
abstract class ProductImageAction extends ProductAction
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_PHOTOS = 8;

    /** The field a refused photo is shown beside. */
    public const FIELD = 'photo';

    /**
     * Locks the actor, checked on the capability, and the Product, and
     * refuses a discontinued one, unless $evenDiscontinued.
     *
     * @throws AuthorizationException
     * @throws TransitionRefused when the Product is discontinued
     * @throws ModelNotFoundException when the Product does not exist
     */
    protected function lockProduct(Model $actor, string $productId, bool $evenDiscontinued = false): Product
    {
        $this->lockActor($actor);

        if (! Str::isUuid($productId)) {
            throw new ModelNotFoundException;
        }

        $productId = Str::lower($productId);
        app(LockProduct::class)->handle($productId);
        $product = Product::query()->findOrFail($productId);

        if (! $evenDiscontinued) {
            $this->editMoveFor($product);
        }

        return $product;
    }

    /**
     * The photo of this Product, read under its lock.
     *
     * @throws ModelNotFoundException
     */
    protected static function photo(Product $product, string $photoId): ProductImage
    {
        return Str::isUuid($photoId)
            ? ProductImage::query()->where('product_id', $product->id)->findOrFail(Str::lower($photoId))
            : throw new ModelNotFoundException;
    }

    /**
     * The reason as kept: needed on an active Product, and not asked for on a draft.
     *
     * @throws InvalidProductDetails
     */
    protected static function photoReason(Product $product, ?string $reason, string $refusal): ?string
    {
        if ($product->status === ProductStatus::Active) {
            return self::reasonFor($reason, $refusal);
        }

        $reason = SupplierAction::trimmed((string) $reason);

        return $reason === '' ? null : $reason;
    }

    /**
     * Each of the Product's photos with its upload, in order.
     *
     * @return list<array{0: ProductImage, 1: UploadRecord}>
     */
    protected static function photos(Product $product): array
    {
        $images = array_values(ProductImage::query()->where('product_id', $product->id)->orderBy('position')->get()->all());
        $uploads = app(Uploads::class)->findMany(array_map(fn (ProductImage $image): string => $image->upload_id, $images));
        $photos = [];

        foreach ($images as $image) {
            if (isset($uploads[$image->upload_id])) {
                $photos[] = [$image, $uploads[$image->upload_id]];
            }
        }

        return $photos;
    }

    /** The main photo: the first that is ready, or none. */
    protected static function mainOf(Product $product): ?string
    {
        foreach (self::photos($product) as [$image, $upload]) {
            if ($upload->status === UploadStatus::Ready) {
                return $image->id;
            }
        }

        return null;
    }

    /**
     * Takes a photo off its Product, inside the Action's transaction with the upload locked: the row
     * goes, the upload is let go of, so a check still running promotes nothing, and it is audited.
     * The caller clears storage once this commits.
     */
    protected function letGo(DiscardUpload $discard, Actor $actor, string $action, Product $product, ProductImage $image, ?string $reason): void
    {
        $wasMain = self::mainOf($product) === $image->id;
        $image->delete();
        $discard->handle($image->upload_id);
        $this->auditPhoto($actor, $action, $product, $image, $reason, $wasMain ? ['was_main' => true] : []);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function auditPhoto(Actor $actor, string $action, Product $product, ProductImage $image, ?string $reason = null, array $extra = []): void
    {
        $this->audit($actor, $action, $product, ['photo' => $image->id, ...$extra, ...($reason === null ? [] : ['reason' => $reason])]);
    }
}
