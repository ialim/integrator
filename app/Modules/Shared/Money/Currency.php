<?php

namespace App\Modules\Shared\Money;

/**
 * The two currencies the platform holds money in (AD-6), each with the
 * decimal places it is kept to. Dollars are for Supplier Costs and the
 * Wholesale Price, which staff alone see.
 */
enum Currency: string
{
    case Naira = 'NGN';
    case Dollar = 'USD';

    /** The decimal places an amount is kept to: the scale of its `numeric` column. */
    public function scale(): int
    {
        return match ($this) {
            self::Naira => 2,
            self::Dollar => 4,
        };
    }

    /** What stands before the figure: "₦" or "USD ". */
    public function sign(): string
    {
        return match ($this) {
            self::Naira => "\u{20A6}",
            self::Dollar => 'USD ',
        };
    }
}
