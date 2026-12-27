<?php

use App\Modules\Catalogue\Actions\QuarantineProduct;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Filament\ProductPage;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\Queries\ProductsOnSale;
use App\Modules\Pricing\Actions\SetMarginFloor;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Actions\SetRangeMarkup;
use App\Modules\Pricing\Queries\PricePreview;
use App\Modules\Pricing\Queries\ProductPrice;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\OnSale;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    StaffConsole::useConsole();
    $this->admin = StaffConsole::admin();
    $this->setRate = fn (string $rate) => app(SetPlatformRate::class)->handle($this->admin, $rate, 'Our bank', '0', 'The bank moved', true);
});

afterEach(fn () => app(Clock::class)->reset());

function priceOf(string $productId): ProductPrice
{
    return app(Products::class)->find($productId)?->price ?? throw new LogicException('The Product has no price record.');
}

it('prices a Product from its Active Supplier\'s cost and its range\'s markup, at the base tier', function () {
    ($this->setRate)('1,330');
    $price = priceOf(OnSale::product($this->admin, 'NVR-0001', '100'));

    expect($price->wholesaleWords())->toBe('USD 125.00')
        ->and($price->sellingWords())->toBe('₦178,718.75, VAT included')
        ->and($price->unit?->beforeVat->words())->toBe('₦166,250.00')
        ->and($price->floorNote())->toBeNull()
        ->and($price->missingWords())->toBeNull();
});

it('follows a new rate, cost, markup and floor at once, with nothing written but the change itself', function () {
    ($this->setRate)('1,330');
    $id = OnSale::product($this->admin, 'NVR-0001', '100');
    $selling = fn (): string => priceOf($id)->sellingWords();

    ($this->setRate)('1,340');
    expect($selling())->toBe('₦180,062.50, VAT included');

    app(SetSupplierCost::class)->handle($this->admin, $id, OnSale::supplier($this->admin), '110', 'The Supplier raised it');
    expect($selling())->toBe('₦198,068.75, VAT included');

    app(SetRangeMarkup::class)->handle($this->admin, OnSale::range($this->admin), '5', 'A sale');
    expect($selling())->toBe('₦171,131.40, VAT included')
        ->and(priceOf($id)->floorNote())->toBe('The margin floor sets this price: before VAT it is 8% over Supplier Cost, because the markup alone comes to less.')
        // The Wholesale Price is cost × (1 + markup), whatever the floor does.
        ->and(priceOf($id)->wholesaleWords())->toBe('USD 115.50');

    app(SetMarginFloor::class)->handle($this->admin, '10', 'Costs rose');
    expect($selling())->toBe('₦174,300.50, VAT included');
});

it('names what is missing instead of a price', function () {
    $id = OnSale::draft($this->admin, 'NVR-0001');
    expect(priceOf($id)->missingWords())->toBe('Missing: an Active Supplier and a Platform Rate.')
        ->and([priceOf($id)->wholesaleWords(), priceOf($id)->sellingWords()])->toBe(['Not worked out yet', 'Not worked out yet']);

    ($this->setRate)('1,330');
    // A cost from a Supplier that is not the Active one prices nothing.
    app(SetSupplierCost::class)->handle($this->admin, $id, OnSale::supplier($this->admin), '100');
    expect(priceOf($id)->missingWords())->toBe('Missing: an Active Supplier.');

    // No Action leaves an Active Supplier without a cost, or a range without a markup.
    DB::table('supplier_costs')->delete();
    DB::table('products')->update(['active_supplier_id' => OnSale::supplier($this->admin)]);
    DB::table('range_markups')->delete();
    expect(priceOf($id)->missingWords())->toBe('Missing: a Supplier Cost from its Active Supplier and a Platform Markup for its range.');
});

it('still gives the Wholesale Price when only the Platform Rate is missing', function () {
    $price = priceOf(OnSale::product($this->admin, 'NVR-0001', '100'));

    expect([$price->wholesaleWords(), $price->sellingWords(), $price->missingWords()])->toBe(['USD 125.00', 'Not worked out yet', 'Missing: a Platform Rate.']);
});

it('shows every member of staff who opens the page both prices, the currency and "VAT included" in words', function (StaffRole $role) {
    ($this->setRate)('1,330');
    $id = OnSale::product($this->admin, 'NVR-0001', '100');
    StaffConsole::signIn($this, $role === StaffRole::Admin ? $this->admin : StaffConsole::active($this->admin, $role, 'Not An Admin'));

    $this->get("/console/products/{$id}")->assertOk()
        ->assertSeeInOrder(['Lifecycle and cost', 'Price now, for one unit', 'Wholesale Price, in US dollars', 'USD 125.00', 'Selling Price at the base tier, in naira', '₦178,718.75, VAT included'])
        ->assertDontSee('The margin floor sets this price')
        ->assertDontSee('data-price-missing', false);
})->with([StaffRole::Admin, StaffRole::Finance, StaffRole::Operations]);

it('says on the page that the floor sets the price, and what is missing', function () {
    $draft = OnSale::draft($this->admin, 'NVR-0002');
    $this->actingAs($this->admin, 'staff');
    Livewire::test(ProductPage::class, ['product' => $draft])->assertOk()->assertSee('Missing: an Active Supplier and a Platform Rate.')->assertSee('Not worked out yet');

    ($this->setRate)('1,330');
    $id = OnSale::product($this->admin, 'NVR-0001', '100');
    app(SetRangeMarkup::class)->handle($this->admin, OnSale::range($this->admin), '5', 'A sale');
    Livewire::test(ProductPage::class, ['product' => $id])->assertSee('₦154,413.00, VAT included')->assertSee('The margin floor sets this price: before VAT it is 8% over Supplier Cost');
});

it('shows no price on the page that adds a Product', function () {
    StaffConsole::signIn($this, $this->admin);
    $this->get('/console/products/new')->assertOk()->assertSee('Lifecycle and cost')->assertDontSee('Price now, for one unit');
});

it('keeps no computed price in any table', function () {
    $columns = array_filter(
        array_merge(...array_map(fn (string $table): array => array_map(fn (string $column): string => "{$table}.{$column}", Schema::getColumnListing($table)), Schema::getTableListing(schemaQualified: false))),
        fn (string $column): bool => preg_match('/price|selling|wholesale|amount|total(?!_jobs)|naira|ngn|kobo/', explode('.', $column)[1]) === 1,
    );

    expect(array_values($columns))->toBe([]);
});

it('gives Pricing only the Products on sale', function () {
    $onSale = OnSale::product($this->admin, 'NVR-0001', '100');
    app(QuarantineProduct::class)->handle($this->admin, OnSale::product($this->admin, 'NVR-0002', '50'), 'A bad batch');
    OnSale::draft($this->admin, 'NVR-0003');
    $products = app(ProductsOnSale::class)->all();

    expect($products)->toHaveCount(1)
        ->and([$products[0]->id, $products[0]->heading(), $products[0]->rangeId, $products[0]->hasActiveSupplier, $products[0]->costUsd])
        ->toBe([$onSale, 'NVR-0001 · Recorder NVR-0001', OnSale::range($this->admin), true, '100.0000']);
});

it('compares the cheapest, the middle one and the dearest Product on sale, now and after', function (array $costs, array $names) {
    ($this->setRate)('1,000');

    foreach ($costs as $sku => $cost) {
        OnSale::product($this->admin, $sku, $cost);
    }

    $table = app(PricePreview::class)->atRate('1100.0000');
    expect(array_map(fn (array $row): string => explode(' ', $row['name'])[0], $table->rows))->toBe($names);
})->with([
    'none' => [[], []],
    'one' => [['A' => '10'], ['A']],
    'two' => [['A' => '20', 'B' => '10'], ['B', 'A']],
    'three' => [['A' => '20', 'B' => '10', 'C' => '30'], ['B', 'A', 'C']],
    'four, the lower middle' => [['A' => '40', 'B' => '10', 'C' => '30', 'D' => '20'], ['B', 'D', 'A']],
    'five, as numbers and not as text' => [['A' => '9', 'B' => '100', 'C' => '20', 'D' => '1000', 'E' => '3'], ['E', 'C', 'D']],
    'equal prices, by SKU' => [['C' => '10', 'B' => '10', 'A' => '10'], ['A', 'B', 'C']],
]);

it('works out now and after with only the waiting rate changed, and leaves out a Product with no price', function () {
    $none = 'No Product is on sale with a price, so there is nothing to compare.';
    OnSale::product($this->admin, 'NVR-0001', '100');
    // Nothing has a price before the first Platform Rate.
    expect(app(PricePreview::class)->atVat('10.0000'))->rows->toBe([])->note->toBe($none);

    ($this->setRate)('1,330');
    $row = fn (string $after): array => [['name' => 'NVR-0001 · Recorder NVR-0001', 'now' => '₦178,718.75', 'after' => $after]];
    expect(app(PricePreview::class)->atVat('10.0000')->rows)->toBe($row('₦182,875.00'))
        ->and(app(PricePreview::class)->atRate('1400.0000')->rows)->toBe($row('₦188,125.00'));
});
