<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Shared\Actions\SettleUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use LogicException;

/**
 * The queued check's verdict on a photo, recorded under the Product's and
 * the upload's locks: ready with its derivatives, refused with its sentence,
 * or unchecked. A photo removed meanwhile, or already settled, is left as it
 * is. Audited, as the system.
 */
#[NeedsNoCapability('Run by the queued check of a photo a staff member added through an Action that checked them')]
final class SettleProductImage extends ProductImageAction
{
    public const AUDIT_READY = 'catalogue.product_photo_ready';

    public const AUDIT_REFUSED = 'catalogue.product_photo_refused';

    public const AUDIT_UNCHECKED = 'catalogue.product_photo_unchecked';

    public function __construct(private readonly Uploads $uploads, private readonly SettleUpload $settle) {}

    /**
     * @param  string  $move  UploadStatus::PROMOTE, REFUSE or GIVE_UP
     * @param  array<int, string>  $media  width => the SHA-256 of its derivative, when promoted
     * @return bool whether this call settled it
     */
    public function handle(string $uploadId, string $move, ?string $refusal = null, array $media = []): bool
    {
        return $this->transaction(function () use ($uploadId, $move, $refusal, $media): bool {
            $found = ProductImage::query()->where('upload_id', $uploadId)->first();

            if ($found === null) {
                return false;
            }

            app(LockProduct::class)->handle($found->product_id);
            app(LockUpload::class)->handle($uploadId);
            $image = ProductImage::query()->find($found->id);
            $upload = $this->uploads->find($uploadId);

            if ($image === null || $upload === null || $upload->discarded || $upload->status !== UploadStatus::Checking) {
                return false;
            }

            if ($move === UploadStatus::PROMOTE) {
                $image->forceFill([
                    'media_320' => $media[320] ?? throw new LogicException('A ready photo has every derivative.'),
                    'media_640' => $media[640] ?? throw new LogicException('A ready photo has every derivative.'),
                    'media_1280' => $media[1280] ?? throw new LogicException('A ready photo has every derivative.'),
                ])->save();
            }

            $this->settle->handle($uploadId, $move, $refusal);
            $this->auditPhoto(Actor::system(), match ($move) {
                UploadStatus::PROMOTE => self::AUDIT_READY,
                UploadStatus::REFUSE => self::AUDIT_REFUSED,
                default => self::AUDIT_UNCHECKED,
            }, Product::query()->findOrFail($image->product_id), $image, $refusal);

            return true;
        });
    }
}
