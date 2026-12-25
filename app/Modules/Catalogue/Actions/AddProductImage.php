<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Images\PhotoRefused;
use App\Modules\Catalogue\Images\ProductPhotoUploads;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Shared\Actions\AttachMultipartUpload;
use App\Modules\Shared\Actions\StartUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Support\Id;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Shared\Uploads\UploadStorage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Operations or an Admin starts adding a photo to a Product (FR-12, AD-14):
 * the upload's intent. It records the photo and its upload, then starts the
 * multipart upload in storage, outside the transaction, and answers a
 * presigned address for each part. The same key from the same person
 * answers the same upload, so a lost answer is asked for again. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class AddProductImage extends ProductImageAction
{
    public const AUDIT_ACTION = 'catalogue.product_photo_added';

    public const REASON_NEEDED = 'Give a reason for adding photos to an active Product. It is kept on record with the change and shown in History.';

    public const TOO_MANY = 'A Product has at most 8 photos.';

    public const REMOVED = 'This photo was removed. Choose it again to add it.';

    public const BAD_KEY = 'This upload could not be started. Reload the page and choose the photo again.';

    public function __construct(
        private readonly Clock $clock,
        private readonly Uploads $uploads,
        private readonly UploadStorage $storage,
        private readonly StartUpload $start,
        private readonly AttachMultipartUpload $attach,
    ) {}

    /**
     * @param  string  $key  the browser's idempotency key for this file
     * @param  int  $size  the size the browser says it has: a first check only
     *
     * @throws InvalidProductDetails when the photo cannot be taken, or the reason is missing
     * @throws TransitionRefused when the Product is discontinued
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     * @throws ProviderFailure when storage gives no answer; the same key tries again
     */
    public function handle(Model $actor, string $productId, string $key, string $fileName, int $size, ?string $reason = null): PhotoUploadIntent
    {
        [$image, $upload] = $this->transaction(fn (): array => $this->record($actor, $productId, $key, $fileName, $size, $reason));

        if ($upload->status === UploadStatus::Uploading && $upload->multipartId === null) {
            $multipartId = $this->storage->startMultipart($upload->storageKey);
            $attached = $this->attach->handle($upload->id, $multipartId);

            // Another answer to the same key got there first, or the photo was removed or sent meanwhile:
            // only this call's own multipart upload goes, never what the key holds for the winner.
            if ($attached?->multipartId !== $multipartId) {
                $this->storage->abort($upload->storageKey, $multipartId);
            }

            $upload = $attached ?? $this->uploads->find($upload->id);

            if ($upload === null || $upload->discarded) {
                throw new InvalidProductDetails(self::FIELD, self::REMOVED);
            }
        }

        return new PhotoUploadIntent(
            $image->id,
            $upload->status,
            $upload->status === UploadStatus::Uploading && $upload->multipartId !== null
                ? $this->storage->partUrls($upload->storageKey, $upload->multipartId, $upload->partCount())
                : [],
            UploadStorage::PART_BYTES,
        );
    }

    /**
     * @return array{0: ProductImage, 1: UploadRecord}
     */
    private function record(Model $actor, string $productId, string $key, string $fileName, int $size, ?string $reason): array
    {
        $product = $this->lockProduct($actor, $productId);
        $owner = Actor::staff((string) $actor->getKey());

        if (! Str::isUuid($key)) {
            throw new InvalidProductDetails(self::FIELD, self::BAD_KEY);
        }

        $key = Str::lower($key);
        $existing = $this->uploads->startedBy($owner, $key);

        if ($existing !== null) {
            $image = ProductImage::query()->where('upload_id', $existing->id)->first();

            if ($existing->discarded || $image === null) {
                throw new InvalidProductDetails(self::FIELD, self::REMOVED);
            }

            return $image->product_id === $product->id ? [$image, $existing] : throw new InvalidProductDetails(self::FIELD, self::BAD_KEY);
        }

        $errors = [];

        if ($size > self::MAX_BYTES) {
            $errors[self::FIELD] = PhotoRefused::TOO_BIG;
        } elseif ($size <= 0) {
            $errors[self::FIELD] = PhotoRefused::BLANK;
        }

        try {
            $reason = self::photoReason($product, $reason, self::REASON_NEEDED);
        } catch (InvalidProductDetails $e) {
            $errors['reason'] = $e->getMessage();
        }

        $photos = self::photos($product);
        $counted = array_filter($photos, fn (array $photo): bool => $photo[1]->status !== UploadStatus::Refused);

        if (count($counted) >= self::MAX_PHOTOS) {
            $errors[self::FIELD] = self::TOO_MANY;
        }

        self::refuseIfAny($errors);

        $upload = $this->start->handle($owner, ProductPhotoUploads::PURPOSE, $key, $fileName, $size);
        $image = (new ProductImage)->forceFill([
            'id' => Id::generate(),
            'product_id' => $product->id,
            'upload_id' => $upload->id,
            'position' => $photos === [] ? 1 : max(array_map(fn (array $photo): int => $photo[0]->position, $photos)) + 1,
            'add_reason' => $reason,
            'created_at' => $this->clock->now(),
        ]);
        $image->save();
        $this->auditPhoto($owner, self::AUDIT_ACTION, $product, $image, $reason);

        return [$image, $upload];
    }
}
