<?php

namespace App\Modules\Pricing\Formulas;

use App\Modules\Pricing\Actions\InvalidPricingInput;
use App\Modules\Shared\Money\Money;
use BcMath\Number;

/**
 * What one unit costs, in naira, as {@see UnitPriceFormula} worked it out.
 * The Selling Price and the price before VAT are each rounded once from the
 * exact figure, and the VAT is the difference between them.
 */
final class UnitPrice
{
    public readonly Money $vat;

    /**
     * @param  Money  $sellingPrice  with VAT: what a customer pays for a unit
     * @param  bool  $floorSetsIt  the margin floor, not the markup and discount, decided the price
     * @param  Number  $exactBeforeVat  in US dollars, unrounded, for checking the floor; never stored and never priced from
     */
    public function __construct(
        public readonly Money $sellingPrice,
        public readonly Money $beforeVat,
        public readonly bool $floorSetsIt,
        public readonly Number $exactBeforeVat,
    ) {
        $this->vat = $sellingPrice->minus($beforeVat);
    }

    /**
     * The line total: the rounded unit × a whole quantity, so nothing is rounded again.
     *
     * @throws InvalidPricingInput when the quantity is below 1
     */
    public function line(int $quantity): Money
    {
        if ($quantity < 1) {
            throw new InvalidPricingInput('quantity', 'A quantity must be 1 or more.');
        }

        return Money::rounded((new Number($this->sellingPrice->amount))->mul($quantity), $this->sellingPrice->currency);
    }
}
