<?php

namespace App\Modules\Catalogue\Queries;

/**
 * One row of the Products list: its SKU, name, brand, model, lifecycle in
 * words and quarantine, its Active Supplier (null until an Admin chooses
 * one) and, for a draft, its "Before it can go live" progress. Staff-only.
 */
final class ProductRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $sku,
        public readonly string $name,
        public readonly ?string $brand,
        public readonly ?string $model,
        public readonly string $status,
        public readonly string $statusLabel,
        public readonly bool $quarantined,
        public readonly ?string $activeSupplierName,
        public readonly ?string $progress,
    ) {}

    /** "None yet" until an Admin chooses one. */
    public function activeSupplierWords(): string
    {
        return $this->activeSupplierName ?? 'None yet';
    }

    /** "On sale", "Quarantined, not on sale", "Not on sale". */
    public function saleWords(): string
    {
        return match (true) {
            $this->quarantined => 'Quarantined, not on sale',
            $this->status === 'active' => 'On sale',
            default => 'Not on sale',
        };
    }
}
