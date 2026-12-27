<?php

use App\Modules\Shared\Money\Currency;
use App\Modules\Shared\Money\InvalidMoney;
use App\Modules\Shared\Money\Money;
use BcMath\Number;

it('keeps naira to 2 decimal places and dollars to 4, exactly', function () {
    expect(Money::naira('5')->amount)->toBe('5.00')
        ->and(Money::naira('1368.0000')->amount)->toBe('1368.00')
        ->and(Money::naira('007.10')->amount)->toBe('7.10')
        ->and(Money::dollars('55.1234')->amount)->toBe('55.1234')
        ->and(Money::dollars('55')->amount)->toBe('55.0000')
        // Far past what a float or a 64-bit whole number of kobo holds.
        ->and(Money::naira('99999999999999999999.99')->plus(Money::naira('0.01'))->amount)->toBe('100000000000000000000.00');
});

it('refuses more decimal places than the currency holds, and anything that is not a plain decimal', function (string $amount, Currency $currency) {
    expect(fn () => Money::of($amount, $currency))->toThrow(InvalidMoney::class);
})->with([
    ['12.345', Currency::Naira], ['1.00001', Currency::Dollar], ['', Currency::Naira], ['1,000', Currency::Naira], ['1e3', Currency::Naira],
    ['₦5', Currency::Naira], ['.5', Currency::Naira], [' 5', Currency::Naira], ["5\n", Currency::Naira],
]);

it('rounds half-up once, to what the currency holds', function (string $exact, Currency $currency, string $amount) {
    expect(Money::rounded(new Number($exact), $currency)->amount)->toBe($amount);
})->with([
    ['13.270875', Currency::Naira, '13.27'],
    ['13.275', Currency::Naira, '13.28'],
    ['13.2749999999', Currency::Naira, '13.27'],
    ['78814.96875', Currency::Naira, '78814.97'],
    ['1.005', Currency::Naira, '1.01'],
    ['-1.005', Currency::Naira, '-1.01'],
    ['-0.001', Currency::Naira, '0.00'],
    ['59.259375', Currency::Dollar, '59.2594'],
]);

it('adds, takes away and compares one currency, and never puts two together', function () {
    $naira = Money::naira('0.10');
    $dollars = Money::dollars('0.10');

    expect($naira->plus(Money::naira('0.20'))->amount)->toBe('0.30')
        ->and($naira->minus(Money::naira('0.30'))->amount)->toBe('-0.20')
        ->and($naira->compare(Money::naira('0.09')))->toBeGreaterThan(0)
        ->and($naira->compare(Money::naira('0.11')))->toBeLessThan(0)
        ->and($naira->compare(Money::naira('0.1')))->toBe(0)
        ->and($naira->equals(Money::naira('0.1')))->toBeTrue()
        ->and($naira->equals($dollars))->toBeFalse();

    foreach (['plus', 'minus', 'compare'] as $together) {
        expect(fn () => $naira->$together($dollars))->toThrow(InvalidMoney::class, 'NGN and USD are never put together.');
    }
});

it('is an amount as text and a currency in JSON', function () {
    expect(json_encode([Money::naira('178718.75'), Money::dollars('55')]))
        ->toBe('[{"amount":"178718.75","currency":"NGN"},{"amount":"55.0000","currency":"USD"}]');
});

it('reads in words with its currency', function () {
    expect(Money::naira('178718750')->words())->toBe('₦178,718,750.00')
        ->and(Money::naira('-38250')->words())->toBe("\u{2212}₦38,250.00")
        ->and(Money::dollars('1234.5678')->words())->toBe('USD 1,234.5678')
        ->and(Money::dollars('55.1250')->words())->toBe('USD 55.125')
        ->and(Money::dollars('55')->words())->toBe('USD 55.00');
});
