<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A Product (FR-12): its identity, measures, returns and compliance answers,
 * and stock and content, in one Product Range. A yes-or-no answer is null
 * until someone gives it. The SKU never changes once saved. Its Supplier
 * Costs are {@see SupplierCost} rows; its markup is Pricing's, and its
 * Active Supplier is Admin's. Its lifecycle runs draft, active,
 * discontinued, and an active one may be quarantined, with the reason.
 * Written only by the Catalogue Product Actions.
 *
 * @property string $id
 * @property string $sku
 * @property string $name
 * @property ?string $brand
 * @property ?string $model
 * @property string $product_range_id
 * @property ?string $unit_of_measure
 * @property ?int $pack_size
 * @property ?string $weight_kg
 * @property ?string $length_cm
 * @property ?string $width_cm
 * @property ?string $height_cm
 * @property ?bool $is_serialised
 * @property ?string $serial_format
 * @property ?int $warranty_months
 * @property bool $warranty_none
 * @property ?int $doa_window_days
 * @property ?string $compliance_reference
 * @property ?bool $is_special_order
 * @property ?bool $is_end_of_life
 * @property ?bool $is_refurbished_or_demo
 * @property ?bool $is_software_or_licence
 * @property ?string $description
 * @property ?int $lead_time_days
 * @property ProductStatus $status
 * @property ?string $active_supplier_id
 * @property bool $quarantined
 * @property ?string $quarantine_reason
 * @property ?CarbonImmutable $created_at
 */
final class Product extends Model
{
    use HasUuidV7;

    protected $table = 'products';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'pack_size' => 'integer',
            'weight_kg' => 'decimal:3',
            'length_cm' => 'decimal:1',
            'width_cm' => 'decimal:1',
            'height_cm' => 'decimal:1',
            'is_serialised' => 'boolean',
            'warranty_months' => 'integer',
            'warranty_none' => 'boolean',
            'doa_window_days' => 'integer',
            'is_special_order' => 'boolean',
            'is_end_of_life' => 'boolean',
            'is_refurbished_or_demo' => 'boolean',
            'is_software_or_licence' => 'boolean',
            'lead_time_days' => 'integer',
            'quarantined' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
