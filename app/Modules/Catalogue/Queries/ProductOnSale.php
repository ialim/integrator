<?php

namespace App\Modules\Catalogue\Queries;

/**
 * A Product on sale as Pricing needs it to work out its price: its range and
 * its Active Supplier's cost in US dollars as stored ("55.0000"), null when
 * that Supplier has none. Staff-only: never on an Integrator surface or API.
 */
final class ProductOnSale
{
    public function __construct(
        public readonly string $id,
        public readonly string $sku,
        public readonly string $name,
        public readonly string $rangeId,
        public readonly bool $hasActiveSupplier,
        public readonly ?string $costUsd,
    ) {}

    /** "NVR-0208 · 8-channel PoE NVR, 2 TB drive". */
    public function heading(): string
    {
        return "{$this->sku} · {$this->name}";
    }
}
