<?php

namespace App\Modules\Catalogue\Images;

use App\Modules\Catalogue\Actions\AbandonProductImage;
use App\Modules\Shared\Uploads\UploadOwner;

/** Product photos, to the kernel's upload clean-up. */
final class ProductPhotoUploads implements UploadOwner
{
    public const PURPOSE = 'catalogue.product_photo';

    public function __construct(private readonly AbandonProductImage $abandon) {}

    public function abandon(string $uploadId): void
    {
        $this->abandon->handle($uploadId);
    }

    public function check(string $uploadId): void
    {
        CheckProductPhoto::dispatch($uploadId)->afterCommit();
    }
}
