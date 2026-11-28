<?php

namespace App\Modules\Catalogue\Queries;

/**
 * One row of the Products list: its SKU, name, range, state in words, and
 * its Active Supplier, or null until an Admin chooses one. Staff-only.
 */
final class ProductRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $sku,
        public readonly string $name,
        public readonly string $rangeName,
        public readonly string $statusLabel,
        public readonly ?string $activeSupplierName,
    ) {}

    /** "None yet" until an Admin chooses one. */
    public function activeSupplierWords(): string
    {
        return $this->activeSupplierName ?? 'None yet';
    }
}
