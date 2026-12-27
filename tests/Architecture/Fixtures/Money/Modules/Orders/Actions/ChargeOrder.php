<?php

namespace ArchFixtures\Money\Modules\Orders\Actions;

use App\Modules\Shared\Money\Money;
use BcMath\Number;

class ChargeOrder
{
    private const FEE = 100;

    /** @param array<string, mixed> $line */
    public function handle(object $order, array $line, Money $unit, string $unitPrice, int $quantity, string $discount): void
    {
        $a = $unitPrice * $quantity;
        $b = $line['cost_usd'] / 2;
        $c = $order->grandTotal % 100;
        $d = self::FEE ** 2;
        $unitPrice *= 1.075;
        $e = bcmul('2', '3', 4);
        $f = new Number('2');
        $g = intdiv($order->balanceKobo(), 100);
        $h = round((float) $unit->amount, 2);
        $plain = $order->sellingPrice ?? '0';
        $i = 3 * $plain;
        $j = 100 - (float) $discount / 100;
        $k = array_map(fn (object $item) => $item->vat * 2, $order->items);
        $l = $order->lines()->avg('price');
        $m = $quantity * (float) (string) $unit;
        $n = array_product([$unitPrice, 2]);
    }

    /** None of these is arithmetic on money. */
    public function allowed(object $order, Money $unit, string $unitPrice, int $quantity, int $seconds, int $total): void
    {
        $a = $quantity * 2;
        $b = intdiv($seconds, 60) % 60;
        $c = count($order->prices) * 2;
        $d = $order->priceCount * 2;
        $e = $total / 10;
        $f = $unit->plus($unit)->compare($unit);
        $g = $unitPrice.' × '.$quantity;
        $plain = $quantity;
        $h = $plain * 2;
        $i = $order->operate() * 2;
    }
}
