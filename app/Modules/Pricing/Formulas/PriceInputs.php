<?php

namespace App\Modules\Pricing\Formulas;

use App\Modules\Pricing\Actions\InvalidPricingInput;
use App\Modules\Shared\Money\Currency;
use App\Modules\Shared\Money\Money;
use BcMath\Number;

/**
 * What one unit's price is worked out from (FR-19): its Supplier Cost, and
 * the markup, discount, margin floor and VAT as percentages and the Platform
 * Rate in naira to one US dollar, each a decimal string as stored. A value
 * no price can come from is refused here, in words.
 */
final class PriceInputs
{
    public readonly Number $cost;

    public readonly Number $markup;

    public readonly Number $discount;

    public readonly Number $floor;

    public readonly Number $vat;

    public readonly Number $rate;

    /**
     * @throws InvalidPricingInput naming the value refused
     */
    public function __construct(Money $cost, string $markup, string $discount, string $floor, string $vat, string $rate)
    {
        $this->cost = self::decimal($cost->amount, 'cost', 'A Supplier Cost');
        $this->markup = self::decimal($markup, 'markup', 'A markup');
        $this->discount = self::decimal($discount, 'discount', 'A discount');
        $this->floor = self::decimal($floor, 'floor', 'The margin floor');
        $this->vat = self::decimal($vat, 'vat', 'The VAT rate');
        $this->rate = self::decimal($rate, 'rate', 'The Platform Rate');

        $refusal = match (true) {
            $cost->currency !== Currency::Dollar => ['cost', 'A Supplier Cost must be in US dollars.'],
            $this->cost->compare(0) <= 0 => ['cost', 'A Supplier Cost must be above zero.'],
            $this->markup->compare(0) < 0 => ['markup', 'A markup cannot be below zero.'],
            $this->discount->compare(0) < 0 => ['discount', 'A discount cannot be below zero.'],
            $this->discount->compare(100) >= 0 => ['discount', 'A discount must be under 100%.'],
            $this->floor->compare(0) < 0 => ['floor', 'The margin floor cannot be below zero.'],
            $this->vat->compare(0) < 0 => ['vat', 'The VAT rate cannot be below zero.'],
            $this->vat->compare(100) > 0 => ['vat', 'The VAT rate cannot be above 100%.'],
            $this->rate->compare(0) <= 0 => ['rate', 'The Platform Rate must be above zero.'],
            default => null,
        };

        if ($refusal !== null) {
            throw new InvalidPricingInput(...$refusal);
        }
    }

    private static function decimal(string $value, string $field, string $subject): Number
    {
        return preg_match('/^-?\d+(\.\d+)?$/D', $value) === 1
            ? new Number($value)
            : throw new InvalidPricingInput($field, "{$subject} must be a decimal number.");
    }
}
