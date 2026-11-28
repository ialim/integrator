<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Actions\UsdAmount;
use Carbon\CarbonImmutable;

/**
 * One Supplier's current cost for a Product: USD as stored ("55.0000"), the
 * date it was set, and whether that Supplier is the Active Supplier.
 * Staff-only: never on an Integrator surface or API.
 */
final class SupplierCostRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $supplierId,
        public readonly string $supplierName,
        public readonly string $costUsd,
        public readonly CarbonImmutable $setOn,
        public readonly bool $isActive,
    ) {}

    /** "USD 55.00". */
    public function words(): string
    {
        return UsdAmount::words($this->costUsd);
    }

    /** "55.00", for a form field. */
    public function plain(): string
    {
        return UsdAmount::plain($this->costUsd);
    }
}
