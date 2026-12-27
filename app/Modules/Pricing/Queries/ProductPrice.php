<?php

namespace App\Modules\Pricing\Queries;

use App\Modules\Pricing\Formulas\UnitPrice;
use App\Modules\Shared\Money\Money;

/**
 * One Product's prices as worked out when read (FR-13, FR-19): the Wholesale
 * Price in US dollars and the base-tier Selling Price in naira, or what is
 * missing for them. Nothing here is stored. Staff-only: never on an
 * Integrator surface or API.
 */
final class ProductPrice
{
    /**
     * @param  Money|null  $wholesale  Supplier Cost × (1 + markup); null when one of the two is missing
     * @param  UnitPrice|null  $unit  null when anything is missing
     * @param  list<string>  $missing  what no price can be worked out without, in words
     * @param  string  $floorWords  the margin floor, "8%"
     */
    public function __construct(
        public readonly ?Money $wholesale,
        public readonly ?UnitPrice $unit,
        public readonly array $missing,
        private readonly string $floorWords,
    ) {}

    /** "USD 125.00", or "Not worked out yet". */
    public function wholesaleWords(): string
    {
        return $this->wholesale?->words() ?? 'Not worked out yet';
    }

    /** "₦178,718.75, VAT included", or "Not worked out yet". */
    public function sellingWords(): string
    {
        return $this->unit === null ? 'Not worked out yet' : $this->unit->sellingPrice->words().', VAT included';
    }

    /** "The margin floor sets this price: …"; null when the markup does. */
    public function floorNote(): ?string
    {
        return $this->unit?->floorSetsIt === true
            ? "The margin floor sets this price: before VAT it is {$this->floorWords} over Supplier Cost, because the markup alone comes to less."
            : null;
    }

    /** "Missing: an Active Supplier and a Platform Rate."; null when nothing is. */
    public function missingWords(): ?string
    {
        if ($this->missing === []) {
            return null;
        }

        $last = $this->missing[count($this->missing) - 1];
        $others = implode(', ', array_slice($this->missing, 0, -1));

        return 'Missing: '.($others === '' ? $last : "{$others} and {$last}").'.';
    }
}
