<?php

use App\Modules\Pricing\Actions\InvalidPricingInput;
use App\Modules\Pricing\Formulas\PriceInputs;
use App\Modules\Pricing\Formulas\UnitPrice;
use App\Modules\Pricing\Formulas\UnitPriceFormula;
use App\Modules\Shared\Money\Money;

/*
 * The addendum's test vectors (Platform Rate NGN 1,330, VAT 7.5%), the
 * matrix's refusals, and random inputs checked against sums done another way.
 */
function unitPrice(string $cost, string $markup = '25', string $discount = '0', string $floor = '8', string $vat = '7.5', string $rate = '1330'): UnitPrice
{
    return UnitPriceFormula::price(new PriceInputs(Money::dollars($cost), $markup, $discount, $floor, $vat, $rate));
}

/** @return array{string, string, string} the price before VAT, the VAT and the Selling Price */
function amountsOf(UnitPrice $price): array
{
    return [$price->beforeVat->amount, $price->vat->amount, $price->sellingPrice->amount];
}

it('prices the plain unit vector, and 1,000 of them', function () {
    $price = unitPrice('100');

    expect(amountsOf($price))->toBe(['166250.00', '12468.75', '178718.75'])
        ->and($price->floorSetsIt)->toBeFalse()
        ->and($price->line(1000)->words())->toBe('₦178,718,750.00')
        ->and($price->line(1)->equals($price->sellingPrice))->toBeTrue();
});

it('prices the "rounding once per unit" vector: 12.345 before VAT is 13.27, and 7 of them 92.89', function () {
    $price = unitPrice('12.345', markup: '0', floor: '0', rate: '1');

    expect($price->sellingPrice->amount)->toBe('13.27')
        // Seven of the unrounded unit would be 92.90.
        ->and($price->line(7)->amount)->toBe('92.89')
        ->and(amountsOf($price))->toBe(['12.35', '0.92', '13.27']);
});

it('prices the discounted unit vector', function () {
    expect(unitPrice('45', discount: '2')->sellingPrice->amount)->toBe('78814.97');
});

it('never goes below the margin floor, and says when the floor sets the price', function (string $markup, string $discount, bool $floorSetsIt, string $beforeVat) {
    $price = unitPrice('100', $markup, $discount);

    expect($price->floorSetsIt)->toBe($floorSetsIt)
        ->and($price->beforeVat->amount)->toBe($beforeVat);
})->with([
    'a markup under it' => ['5', '0', true, '143640.00'],
    'a discount past the headroom' => ['25', '20', true, '143640.00'],
    'a markup equal to it' => ['8', '0', false, '143640.00'],
    // 1.25 × 0.864 is exactly 1.08; a ten-thousandth of a percent more is under it.
    'a discount that uses all the headroom' => ['25', '13.6', false, '143640.00'],
    'a discount just past it' => ['25', '13.6001', true, '143640.00'],
]);

it('takes the edges: no VAT, 100% VAT and a discount just under 100%', function () {
    expect(amountsOf(unitPrice('100', vat: '0')))->toBe(['166250.00', '0.00', '166250.00'])
        ->and(amountsOf(unitPrice('100', vat: '100')))->toBe(['166250.00', '166250.00', '332500.00'])
        ->and(unitPrice('100', discount: '99.9999')->floorSetsIt)->toBeTrue();
});

it('refuses, in words, what no price can come from', function (array $inputs, string $field, string $words) {
    try {
        unitPrice(...['cost' => '100', ...$inputs]);
        $this->fail('It was not refused.');
    } catch (InvalidPricingInput $e) {
        expect([$e->field, $e->getMessage()])->toBe([$field, $words]);
    }
})->with([
    [['discount' => '100'], 'discount', 'A discount must be under 100%.'],
    [['discount' => '100.0001'], 'discount', 'A discount must be under 100%.'],
    [['discount' => '-0.0001'], 'discount', 'A discount cannot be below zero.'],
    [['vat' => '-1'], 'vat', 'The VAT rate cannot be below zero.'],
    [['vat' => '100.0001'], 'vat', 'The VAT rate cannot be above 100%.'],
    [['cost' => '0'], 'cost', 'A Supplier Cost must be above zero.'],
    [['rate' => '0'], 'rate', 'The Platform Rate must be above zero.'],
    [['rate' => '-1'], 'rate', 'The Platform Rate must be above zero.'],
    [['markup' => '-1'], 'markup', 'A markup cannot be below zero.'],
    [['floor' => '-1'], 'floor', 'The margin floor cannot be below zero.'],
    [['markup' => '1e2'], 'markup', 'A markup must be a decimal number.'],
]);

it('refuses a cost in naira, and a quantity below 1', function () {
    expect(fn () => new PriceInputs(Money::naira('100'), '25', '0', '8', '7.5', '1330'))->toThrow(InvalidPricingInput::class, 'A Supplier Cost must be in US dollars.')
        ->and(fn () => unitPrice('100')->line(0))->toThrow(InvalidPricingInput::class, 'A quantity must be 1 or more.')
        ->and(fn () => unitPrice('100')->line(-1))->toThrow(InvalidPricingInput::class, 'A quantity must be 1 or more.');
});

it('holds for random inputs: the floor, one half-up rounding, and unit × quantity', function () {
    mt_srand(20261227);
    // Ten-thousandths, as whole numbers written out: 7.5% is 75000.
    $decimal = fn (int $tenThousandths): string => intdiv($tenThousandths, 10_000).'.'.str_pad((string) ($tenThousandths % 10_000), 4, '0', STR_PAD_LEFT);

    for ($i = 0; $i < 2_000; $i++) {
        [$cost, $markup, $discount, $floor, $vat, $rate] = [mt_rand(1, 500_000_000), mt_rand(0, 2_000_000), mt_rand(0, 999_999), mt_rand(0, 500_000), mt_rand(0, 1_000_000), mt_rand(1, 99_999_999)];
        $quantity = mt_rand(1, 5_000);
        $price = unitPrice(...array_map($decimal, [$cost, $markup, $discount, $floor, $vat, $rate]));
        $case = json_encode(compact('cost', 'markup', 'discount', 'floor', 'vat', 'rate', 'quantity'));

        // The same in whole numbers only: every factor over 10^6 (a percentage) or 10^4 (dollars, the rate).
        $marked = bcmul((string) (1_000_000 + $markup), (string) (1_000_000 - $discount), 0);
        $floored = bcmul((string) (1_000_000 + $floor), '1000000', 0);
        $factor = bccomp($marked, $floored, 0) >= 0 ? $marked : $floored;
        $top = bcmul(bcmul(bcmul((string) $cost, $factor, 0), (string) (1_000_000 + $vat), 0), (string) $rate, 0);
        // Over 10^(4 + 12 + 6 + 4); in kobo, over 10^24. Half-up: add half, then drop the rest.
        $kobo = bcdiv(bcadd($top, '5'.str_repeat('0', 23), 0), '1'.str_repeat('0', 24), 0);

        expect(str_replace('.', '', $price->sellingPrice->amount))->toBe(str_pad($kobo, 3, '0', STR_PAD_LEFT), $case)
            ->and(bccomp((string) $price->exactBeforeVat, bcmul($decimal($cost), bcadd('1', bcdiv($decimal($floor), '100', 6), 6), 10), 10))->toBeGreaterThanOrEqual(0, $case)
            ->and($price->beforeVat->plus($price->vat)->equals($price->sellingPrice))->toBeTrue($case)
            ->and($price->line($quantity)->amount)->toBe(bcmul($price->sellingPrice->amount, (string) $quantity, 2), $case);
    }
});

it('works out the Wholesale Price as cost × (1 + markup), to 4 decimals at most', function () {
    expect(UnitPriceFormula::wholesale(Money::dollars('100'), '25.0000')->words())->toBe('USD 125.00')
        ->and(UnitPriceFormula::wholesale(Money::dollars('55.1234'), '25')->words())->toBe('USD 68.9043');
});
