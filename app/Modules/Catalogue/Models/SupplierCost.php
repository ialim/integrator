<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Shared\Support\HasUuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One Product's Supplier Cost from one recorded Supplier (FR-12, FR-14): USD
 * as numeric(14,4), above zero, and the date it was set, in West Africa
 * Time. One row per Product and Supplier; the row holds the current cost,
 * and the audit trail the earlier ones. Staff-only: never on an Integrator
 * surface. Written only by SetSupplierCost.
 *
 * @property string $id
 * @property string $product_id
 * @property string $supplier_id
 * @property string $cost_usd
 * @property CarbonImmutable $set_on
 */
final class SupplierCost extends Model
{
    use HasUuidV7;

    protected $table = 'supplier_costs';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_usd' => 'decimal:4',
            'set_on' => 'immutable_date',
        ];
    }
}
