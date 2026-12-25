<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One photo of a Product (FR-12): its upload, its place among the others,
 * and the hash of each WebP derivative once its checks have passed. Written
 * only by the Catalogue photo Actions.
 *
 * @property string $id
 * @property string $product_id
 * @property string $upload_id
 * @property int $position
 * @property ?string $add_reason
 * @property ?string $media_320
 * @property ?string $media_640
 * @property ?string $media_1280
 * @property CarbonImmutable $created_at
 */
final class ProductImage extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'product_images';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
