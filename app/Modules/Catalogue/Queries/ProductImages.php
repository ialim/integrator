<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Support\Str;

/** Reads Products' photos for the console. Read-only. */
final class ProductImages
{
    public function __construct(private readonly Uploads $uploads) {}

    /**
     * The Product's photos in order, the main one marked.
     *
     * @return list<ProductImageRow>
     */
    public function of(string $productId): array
    {
        if (! Str::isUuid($productId)) {
            return [];
        }

        $images = array_values(ProductImage::query()->where('product_id', $productId)->orderBy('position')->get()->all());
        $uploads = $this->uploads->findMany(array_map(fn (ProductImage $image): string => $image->upload_id, $images));
        $rows = [];
        $mainFound = false;

        foreach ($images as $image) {
            $upload = $uploads[$image->upload_id] ?? null;

            if ($upload === null) {
                continue;
            }

            $ready = $upload->status === UploadStatus::Ready;
            $rows[] = new ProductImageRow(
                $image->id,
                $upload->fileName,
                $upload->size ?? $upload->declaredSize,
                $upload->status,
                $upload->refusal,
                $ready && ! $mainFound,
                $ready ? [320 => (string) $image->media_320, 640 => (string) $image->media_640, 1280 => (string) $image->media_1280] : [],
            );
            $mainFound = $mainFound || $ready;
        }

        return $rows;
    }

    /**
     * Only the photos that may be shown.
     *
     * @return list<ProductImageRow>
     */
    public function readyOf(string $productId): array
    {
        return array_values(array_filter($this->of($productId), fn (ProductImageRow $row): bool => $row->isReady()));
    }

    public function find(string $productId, string $photoId): ?ProductImageRow
    {
        foreach ($this->of($productId) as $row) {
            if ($row->id === $photoId) {
                return $row;
            }
        }

        return null;
    }

    /** Whether a photo that passed its checks, and has not been removed, has this derivative. */
    public function serves(string $sha256): bool
    {
        $uploadIds = ProductImage::query()
            ->where('media_320', $sha256)
            ->orWhere('media_640', $sha256)
            ->orWhere('media_1280', $sha256)
            ->pluck('upload_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        foreach ($this->uploads->findMany($uploadIds) as $upload) {
            if ($upload->status === UploadStatus::Ready && ! $upload->discarded) {
                return true;
            }
        }

        return false;
    }
}
