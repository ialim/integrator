<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Queries\ProductRecord;
use Database\Factories\ActionFactory;

/**
 * A draft Product created through {@see CreateProduct}; pass the acting
 * staff member as `actor`, and `details` with at least `product_range_id`.
 * {@see self::COMPLETE} answers every field. Test values only.
 *
 * @extends ActionFactory<ProductRecord>
 */
final class ProductFactory extends ActionFactory
{
    /** Every field answered, but the range. Test values only. */
    public const COMPLETE = [
        'sku' => 'NVR-0208',
        'name' => '8-channel PoE NVR, 2 TB drive',
        'brand' => 'Northgate',
        'model' => 'NV8P2',
        'unit_of_measure' => 'each',
        'pack_size' => '1',
        'weight_kg' => '1.85',
        'length_cm' => '32',
        'width_cm' => '25.5',
        'height_cm' => '5',
        'is_serialised' => 'yes',
        'serial_format' => 'NV8P2-########',
        'warranty_months' => '24',
        'warranty_none' => false,
        'doa_window_days' => '30',
        'compliance_reference' => null,
        'is_special_order' => 'no',
        'is_end_of_life' => 'no',
        'is_refurbished_or_demo' => 'no',
        'is_software_or_licence' => 'no',
        'description' => 'Records up to eight PoE cameras to a 2 TB drive.',
        'lead_time_days' => '0',
    ];

    protected function action(): string
    {
        return CreateProduct::class;
    }

    protected function definition(): array
    {
        return ['details' => ['sku' => 'CAM-0415', 'name' => '8MP PoE bullet camera']];
    }
}
