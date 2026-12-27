<?php

namespace App\Modules\Pricing\Formulas;

use App\Modules\Shared\Money\Currency;
use App\Modules\Shared\Money\Money;
use BcMath\Number;

/**
 * The one unit-price formula (FR-19, AD-7). In US dollars before VAT, a unit
 * is its Supplier Cost × the larger of (1 + markup) × (1 − discount) and
 * (1 + margin floor). Times (1 + VAT) and the Platform Rate, it is the
 * Selling Price in naira. Every step is an exact decimal; the Money type
 * rounds the result once.
 */
final class UnitPriceFormula
{
    public static function price(PriceInputs $inputs): UnitPrice
    {
        $marked = self::raisedBy($inputs->markup)->mul(self::raisedBy($inputs->discount->mul(-1)));
        $floor = self::raisedBy($inputs->floor);
        $floorSetsIt = $floor->compare($marked) > 0;

        $beforeVat = $inputs->cost->mul($floorSetsIt ? $floor : $marked);
        $naira = $beforeVat->mul($inputs->rate);

        return new UnitPrice(
            Money::rounded($naira->mul(self::raisedBy($inputs->vat)), Currency::Naira),
            Money::rounded($naira, Currency::Naira),
            $floorSetsIt,
            $beforeVat,
        );
    }

    /** Supplier Cost × (1 + markup), in US dollars, for reading only: nothing is priced from it. */
    public static function wholesale(Money $cost, string $markup): Money
    {
        return Money::rounded((new Number($cost->amount))->mul(self::raisedBy(new Number($markup))), $cost->currency);
    }

    /** 1 + a percentage, exactly: 7.5 is 1.075. */
    private static function raisedBy(Number $percent): Number
    {
        return $percent->mul('0.01')->add(1);
    }
}
