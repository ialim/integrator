<?php

namespace ArchFixtures\Money\Modules\Orders\Actions;

use App\Modules\Shared\Money\Money;

class SplitOrder
{
    private ?Money $deposit = null;

    public function __construct(private Money $whole, private int $parts) {}

    public function names(object $rule, int $total): void
    {
        $a = $total * $rule->percent / 100;
        $b = $total * $rule->percentage;
        $c = $total * $rule->tax;
        $d = 2 * $rule->markups[0];
        $e = 2 * $rule->discounts[0];
        $f = 2 * $rule->rates[0];
        $g = 2 * $rule->margins[0];
        $h = 2 * $rule->balances[0];
        $i = 2 * $rule->refunds[0];
    }

    /** @param list<array<string, mixed>> $lines */
    public function bound(object $order, array $lines, array $prices): void
    {
        foreach ($prices as $each) {
            $a = $each * 2;
        }

        foreach ($lines as ['cost_usd' => $paid, 'quantity' => $many]) {
            $b = $paid * 2;
            $c = $many * 2;
        }

        [$first, $second] = $prices;
        $d = $second / 2;
        ['price' => $asked, 'quantity' => $pieces] = $order->line;
        $e = $asked * 2;
        $f = $pieces * 2;
    }

    public function typed(int|Money $either, int|string $neither): void
    {
        $a = (float) (string) $this->whole / $this->parts;
        $b = (float) (string) $this->deposit * 2;
        $c = 2 * (int) $either;
        $d = $this->parts * 2;
        $e = 2 * (int) $neither;
    }
}
