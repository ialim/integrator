<?php

use Tests\Architecture\Support\MoneyArithmeticScanner;
use Tests\Architecture\Support\RealScans;
use Tests\Architecture\Support\Violation;

/** @return list<Violation> */
function moneyFixtureViolations(): array
{
    return (new MoneyArithmeticScanner)->scan([archFixture('Money')], ['/Fixtures/Money/Modules/Pricing/'], ['/Fixtures/Money/Modules/Shared/Money/']);
}

it('does arithmetic on money only in Pricing (AD-7)', function () {
    $violations = RealScans::moneyArithmetic();

    if (withFixtures()) {
        array_push($violations, ...moneyFixtureViolations());
    }

    expect($violations)->toBeEmpty(Violation::report('AD-7, only Pricing multiplies or divides money,', $violations));
});

it('reports each multiplication, division and percentage of money outside Pricing, by file and line', function () {
    $modules = 'tests/Architecture/Fixtures/Money/Modules';

    expect(locations(moneyFixtureViolations()))->toBe([
        "{$modules}/Orders/Actions/ChargeOrder.php:6",  // use BcMath\Number
        "{$modules}/Orders/Actions/ChargeOrder.php:15", // $unitPrice * $quantity
        "{$modules}/Orders/Actions/ChargeOrder.php:16", // $line['cost_usd'] / 2
        "{$modules}/Orders/Actions/ChargeOrder.php:17", // $order->grandTotal % 100
        "{$modules}/Orders/Actions/ChargeOrder.php:18", // self::FEE ** 2
        "{$modules}/Orders/Actions/ChargeOrder.php:19", // $unitPrice *= 1.075
        "{$modules}/Orders/Actions/ChargeOrder.php:20", // bcmul()
        "{$modules}/Orders/Actions/ChargeOrder.php:21", // new Number
        "{$modules}/Orders/Actions/ChargeOrder.php:22", // intdiv() of ->balanceKobo()
        "{$modules}/Orders/Actions/ChargeOrder.php:23", // round() of $unit->amount
        "{$modules}/Orders/Actions/ChargeOrder.php:25", // a plain name given a price the line before
        "{$modules}/Orders/Actions/ChargeOrder.php:26", // a percentage: $discount / 100
        "{$modules}/Orders/Actions/ChargeOrder.php:27", // $item->vat * 2 inside a closure
        "{$modules}/Orders/Actions/ChargeOrder.php:28", // ->avg('price')
        "{$modules}/Orders/Actions/ChargeOrder.php:29", // a parameter typed Money
        "{$modules}/Orders/Actions/ChargeOrder.php:30", // array_product()
        "{$modules}/Orders/Actions/SplitOrder.php:15", // ->percent
        "{$modules}/Orders/Actions/SplitOrder.php:16", // ->percentage
        "{$modules}/Orders/Actions/SplitOrder.php:17", // ->tax
        "{$modules}/Orders/Actions/SplitOrder.php:18", // ->markups[0]
        "{$modules}/Orders/Actions/SplitOrder.php:19", // ->discounts[0]
        "{$modules}/Orders/Actions/SplitOrder.php:20", // ->rates[0]
        "{$modules}/Orders/Actions/SplitOrder.php:21", // ->margins[0]
        "{$modules}/Orders/Actions/SplitOrder.php:22", // ->balances[0]
        "{$modules}/Orders/Actions/SplitOrder.php:23", // ->refunds[0]
        "{$modules}/Orders/Actions/SplitOrder.php:30", // foreach over $prices
        "{$modules}/Orders/Actions/SplitOrder.php:34", // foreach destructuring 'cost_usd'
        "{$modules}/Orders/Actions/SplitOrder.php:39", // destructured from $prices
        "{$modules}/Orders/Actions/SplitOrder.php:41", // destructured from 'price'
        "{$modules}/Orders/Actions/SplitOrder.php:47", // a promoted property typed Money
        "{$modules}/Orders/Actions/SplitOrder.php:48", // a property typed ?Money
        "{$modules}/Orders/Actions/SplitOrder.php:49", // a parameter typed int|Money
        "{$modules}/Orders/Filament/views/order.blade.php:3",  // @php(...)
        "{$modules}/Orders/Filament/views/order.blade.php:5",  // {{ ... }}
        "{$modules}/Orders/Filament/views/order.blade.php:6",  // @if (...)
        "{$modules}/Orders/Filament/views/order.blade.php:7",  // :value="..."
        "{$modules}/Orders/Filament/views/order.blade.php:10", // {!! ... !!}
        "{$modules}/Orders/Filament/views/order.blade.php:14", // @php ... @endphp
        "{$modules}/Orders/Filament/views/order.blade.php:16", // :value='...'
        "{$modules}/Orders/Queries/OrderReport.php:9", // coalesce(unit_price, 0) * quantity
        "{$modules}/Orders/Queries/OrderReport.php:10", // quantity * coalesce(...)
        "{$modules}/Orders/Queries/OrderReport.php:11", // case ... end * quantity
        "{$modules}/Orders/Queries/OrderReport.php:12", // a cast
        "{$modules}/Orders/Queries/OrderReport.php:13", // sum() filter (...)
        "{$modules}/Orders/Queries/OrderReport.php:14", // a subquery
        "{$modules}/Orders/Queries/OrderReport.php:15", // avg(case ... end)
        "{$modules}/Orders/Queries/OrderReport.php:16", // storedAs()
        "{$modules}/Orders/Queries/OrderReport.php:17", // virtualAs()
        "{$modules}/Orders/Queries/OrderReport.php:18", // generatedAs()
        "{$modules}/Orders/Queries/OrderTotals.php:11", // selectRaw('unit_price * quantity')
        "{$modules}/Orders/Queries/OrderTotals.php:12", // whereRaw('cost_usd / 2')
        "{$modules}/Orders/Queries/OrderTotals.php:13", // avg(price)
        "{$modules}/Orders/Queries/OrderTotals.php:14", // "{$column} * vat_percent"
        "{$modules}/Orders/Queries/OrderTotals.php:18", // the line of the * in a heredoc
        "{$modules}/Orders/Queries/OrderTotals.php:20", // round() in joined text
        "{$modules}/Orders/Queries/OrderTotals.php:21", // DB::raw('quantity * 1.075 * price')
        "{$modules}/Shared/Money/Money.php:18", // ->mul() in the Money type itself
        "{$modules}/Shared/Money/Money.php:19", // bcdiv()
        "{$modules}/Shared/Money/Money.php:20", // *
    ]);
});

it('catches money arithmetic planted in a real module, in PHP, in SQL and in a view', function (string $relative, string $code, int $line) {
    expect(RealScans::withPlanted($relative, $code, RealScans::moneyArithmetic(...)))->toBe(["{$relative}:{$line}"]);
})->with([
    'PHP' => ['app/Modules/Orders/Actions/ArchPlantedCharge.php', <<<'PHP'
        <?php

        namespace App\Modules\Orders\Actions;

        class ArchPlantedCharge
        {
            public function handle(string $unitPrice, int $quantity): mixed
            {
                return $unitPrice * $quantity;
            }
        }
        PHP, 9],
    'SQL' => ['app/Modules/Reporting/Queries/ArchPlantedTotals.php', <<<'PHP'
        <?php

        namespace App\Modules\Reporting\Queries;

        class ArchPlantedTotals
        {
            public function handle(\Illuminate\Database\Query\Builder $orders): mixed
            {
                return $orders->selectRaw('unit_price * quantity');
            }
        }
        PHP, 9],
    'the Money type' => ['app/Modules/Shared/Money/ArchPlantedMoney.php', <<<'PHP'
        <?php

        namespace App\Modules\Shared\Money;

        class ArchPlantedMoney
        {
            public function times(\BcMath\Number $exact): mixed
            {
                return $exact->mul(2);
            }
        }
        PHP, 9],
    'a view' => ['app/Modules/Catalogue/Filament/views/arch-planted.blade.php', "<p>\n    {{ \$price * 1.075 }}\n</p>\n", 2],
]);
