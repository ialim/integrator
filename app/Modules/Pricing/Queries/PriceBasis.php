<?php

namespace App\Modules\Pricing\Queries;

use App\Modules\Pricing\Actions\Percentage;
use App\Modules\Pricing\Formulas\PriceInputs;
use App\Modules\Pricing\Formulas\UnitPriceFormula;
use App\Modules\Shared\Money\Money;

/**
 * Everything but a Product's own cost that its price is worked out from: each
 * range's markup, the margin floor, the VAT rate and the Platform Rate. It
 * prices any number of Products without reading again, and gives the same
 * basis with one rate changed, for "after". The four are separate reads, so a
 * change saved between them can mix old and new: good enough to show a price,
 * not to keep one. See {@see ProductPrices::inForce()}.
 */
final class PriceBasis
{
    /** The base tier takes no discount. */
    private const NO_DISCOUNT = '0';

    /**
     * @param  array<string, string>  $markups  percentages by range id
     * @param  string|null  $rate  naira to one US dollar; null until the first is set
     */
    public function __construct(
        private readonly array $markups,
        private readonly string $floor,
        public readonly string $vat,
        public readonly ?string $rate,
    ) {}

    public function withVat(string $vat): self
    {
        return new self($this->markups, $this->floor, $vat, $this->rate);
    }

    public function withRate(string $rate): self
    {
        return new self($this->markups, $this->floor, $this->vat, $rate);
    }

    /**
     * @param  string|null  $costUsd  the Active Supplier's cost, as stored
     */
    public function price(string $rangeId, bool $hasActiveSupplier, ?string $costUsd): ProductPrice
    {
        $markup = $this->markups[$rangeId] ?? null;
        $cost = $hasActiveSupplier && $costUsd !== null ? Money::dollars($costUsd) : null;
        $missing = array_keys(array_filter([
            'an Active Supplier' => ! $hasActiveSupplier,
            'a Supplier Cost from its Active Supplier' => $hasActiveSupplier && $cost === null,
            'a Platform Markup for its range' => $markup === null,
            'a Platform Rate' => $this->rate === null,
        ]));

        return new ProductPrice(
            $cost === null || $markup === null ? null : UnitPriceFormula::wholesale($cost, $markup),
            $cost === null || $markup === null || $this->rate === null
                ? null
                : UnitPriceFormula::price(new PriceInputs($cost, $markup, self::NO_DISCOUNT, $this->floor, $this->vat, $this->rate)),
            $missing,
            Percentage::words($this->floor),
        );
    }
}
