<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Actions\AddProductImage;
use App\Modules\Catalogue\Actions\CompleteProductImage;
use App\Modules\Catalogue\Actions\DiscontinueProduct;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\QuarantineProduct;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Images\CheckProductPhoto;
use App\Modules\Catalogue\Models\ProductImage;
use App\Modules\Catalogue\Queries\ProductRanges;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Providers\ProviderErrored;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Models\StaffMember;
use Aws\Exception\AwsException;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\FirstAdminFactory;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Imagick;
use LogicException;

/**
 * Four Products, through the Catalogue Actions by the founder's Admin, so
 * the Products pages have each state to check:
 *
 * - CAM-0415 in IP cameras, a draft with gaps (only its identity is given,
 *   the range needs a compliance reference, and it has no Active Supplier);
 * - NVR-0208 in Recorders, active, every field answered, two Supplier Costs
 *   and Northgate as its Active Supplier;
 * - NVR-0416 in Recorders, active and quarantined, with its reason;
 * - NVR-0104 in Recorders, discontinued, with its reason.
 *
 * With object storage configured and answering, NVR-0208 also has one photo
 * of a test pattern, ready. Adds the two ranges and the three Suppliers first when they are missing;
 * adds nothing when the Products are already there. Test values only.
 */
final class ProductsScenario
{
    public const WITH_GAPS = 'CAM-0415';

    public const COMPLETE = 'NVR-0208';

    public const QUARANTINED = 'NVR-0416';

    public const DISCONTINUED = 'NVR-0104';

    public const QUARANTINE_REASON = 'A batch failed its power-on test at goods-in; held until the Supplier replies.';

    public const DISCONTINUE_REASON = 'Replaced by the 8-channel NVR-0208; the maker has stopped the 4-channel model.';

    public const PHOTO = 'nvr-0208-front.jpg';

    public function __invoke(): void
    {
        ActionFactory::assertAvailable();
        (new ProductRangesScenario)();
        (new SuppliersScenario)();

        $admin = StaffMember::query()->where('is_founder', true)->first() ?? FirstAdminFactory::new()->create();
        $existing = array_map(fn ($product) => strtoupper($product->sku), app(Products::class)->list());
        $ranges = [];

        foreach (app(ProductRanges::class)->all() as $range) {
            $ranges[$range->name] = $range->id;
        }

        $suppliers = [];

        foreach (app(Suppliers::class)->list() as $supplier) {
            $suppliers[$supplier->legalName] = $supplier->id;
        }

        $range = fn (string $name): string => $ranges[$name] ?? throw new LogicException("The {$name} range is missing.");
        $northgate = $suppliers[SuppliersScenario::APPROVED] ?? throw new LogicException('The approved Supplier is missing.');

        if (! in_array(self::WITH_GAPS, $existing, true)) {
            ProductFactory::new()->create(['actor' => $admin, 'details' => [
                'sku' => self::WITH_GAPS,
                'name' => '8MP PoE bullet camera',
                'brand' => 'Northgate',
                'model' => 'BL8P',
                'product_range_id' => $range('IP cameras'),
            ]]);
        }

        // Live: every line clear, bought from Northgate.
        $live = function (array $details, string $cost) use ($admin, $range, $northgate): string {
            $product = ProductFactory::new()->create(['actor' => $admin, 'details' => [...ProductFactory::COMPLETE, ...$details, 'product_range_id' => $range('Recorders')]]);
            app(SetSupplierCost::class)->handle($admin, $product->id, $northgate, $cost);
            app(SetFirstActiveSupplier::class)->handle($admin, $product->id, $northgate);
            app(MakeProductActive::class)->handle($admin, $product->id);

            return $product->id;
        };

        if (! in_array(self::COMPLETE, $existing, true)) {
            $id = $live([], '96.50');
            app(SetSupplierCost::class)->handle($admin, $id, $suppliers[SuppliersScenario::APPROVED_WITH_REASON], '99.00');
            $this->addPhoto($admin, $id);
        }

        if (! in_array(self::QUARANTINED, $existing, true)) {
            $id = $live(['sku' => self::QUARANTINED, 'name' => '16-channel PoE NVR, 4 TB drive', 'model' => 'NV16P4', 'serial_format' => 'NV16P4-########'], '182.00');
            app(QuarantineProduct::class)->handle($admin, $id, self::QUARANTINE_REASON);
        }

        if (! in_array(self::DISCONTINUED, $existing, true)) {
            $id = $live(['sku' => self::DISCONTINUED, 'name' => '4-channel PoE NVR, 1 TB drive', 'model' => 'NV4P1', 'serial_format' => 'NV4P1-########'], '61.25');
            app(DiscontinueProduct::class)->handle($admin, $id, self::DISCONTINUE_REASON);
        }
    }

    /** One ready photo, sent as a browser would; none where storage is not configured or does not answer. */
    private function addPhoto(StaffMember $admin, string $product): void
    {
        $bucket = config('filesystems.disks.s3.bucket');

        if (blank($bucket)) {
            return;
        }

        $picture = new Imagick;
        $picture->newPseudoImage(1600, 1200, 'plasma:gray-steelblue');
        $picture->setImageFormat('jpeg');
        $bytes = $picture->getImageBlob();

        try {
            $intent = app(AddProductImage::class)->handle($admin, $product, Id::generate(), self::PHOTO, strlen($bytes), 'A test pattern, seeded');
            $upload = ProductImage::query()->findOrFail($intent->photoId)->upload_id;
            $sent = Upload::query()->findOrFail($upload);

            foreach (str_split($bytes, $intent->partBytes) as $i => $part) {
                $disk = Storage::disk('s3');
                assert($disk instanceof AwsS3V3Adapter);
                $disk->getClient()->uploadPart(['Bucket' => $bucket, 'Key' => $sent->storage_key, 'UploadId' => $sent->multipart_id, 'PartNumber' => $i + 1, 'Body' => $part]);
            }

            app(CompleteProductImage::class)->handle($admin, $product, $intent->photoId);
            CheckProductPhoto::dispatchSync($upload);
        } catch (ProviderErrored|AwsException) {
            // The Products are what the pages need; the photo can wait for storage.
        }
    }
}
