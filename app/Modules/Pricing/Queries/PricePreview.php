<?php

namespace App\Modules\Pricing\Queries;

use App\Modules\Catalogue\Queries\ProductOnSale;
use App\Modules\Catalogue\Queries\ProductsOnSale;
use App\Modules\Shared\Approvals\BeforeAndAfter;
use App\Modules\Shared\Money\Money;

/**
 * What up to three real Products cost now and would cost after a waiting
 * Platform Rate or VAT change: of those on sale with a price, the cheapest,
 * the middle one and the dearest, for one unit at the base tier, VAT
 * included. Worked out from what is in force when read; nothing is kept.
 */
final class PricePreview
{
    public function __construct(private readonly ProductPrices $prices, private readonly ProductsOnSale $products) {}

    /** At another Platform Rate, as stored. */
    public function atRate(string $rate): BeforeAndAfter
    {
        $now = $this->prices->inForce();

        return $this->between($now, $now->withRate($rate));
    }

    /** At another VAT rate, as stored. */
    public function atVat(string $vat): BeforeAndAfter
    {
        $now = $this->prices->inForce();

        return $this->between($now, $now->withVat($vat));
    }

    private function between(PriceBasis $now, PriceBasis $after): BeforeAndAfter
    {
        $priced = [];

        foreach ($this->products->all() as $product) {
            $price = self::sellingPrice($now, $product);

            if ($price !== null) {
                $priced[] = ['product' => $product, 'now' => $price];
            }
        }

        usort($priced, fn (array $a, array $b): int => $a['now']->compare($b['now']) ?: strcmp($a['product']->sku, $b['product']->sku));
        $rows = [];

        // The lower middle of an even number; one or two Products are shown once each.
        foreach ($priced === [] ? [] : array_unique([0, intdiv(count($priced) - 1, 2), count($priced) - 1]) as $place) {
            ['product' => $product, 'now' => $price] = $priced[$place];
            $rows[] = ['name' => $product->heading(), 'now' => $price->words(), 'after' => self::sellingPrice($after, $product)?->words() ?? 'No price'];
        }

        return new BeforeAndAfter(
            heading: 'What Products would cost',
            caption: 'Selling Price of one unit in naira, VAT included, with no discount',
            item: 'Product',
            rows: $rows,
            note: match (count($rows)) {
                0 => 'No Product is on sale with a price, so there is nothing to compare.',
                1 => 'The one Product on sale with a price.',
                2 => 'The two Products on sale with a price.',
                default => 'The cheapest Product on sale, the middle one and the dearest.',
            },
        );
    }

    private static function sellingPrice(PriceBasis $basis, ProductOnSale $product): ?Money
    {
        return $basis->price($product->rangeId, $product->hasActiveSupplier, $product->costUsd)->unit?->sellingPrice;
    }
}
