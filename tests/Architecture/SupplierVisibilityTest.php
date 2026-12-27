<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Papers\PaperEvidence;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\Queries\SupplierPapers;
use App\Modules\Pricing\Actions\RequestVatRateChange;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierBankDetailsOnFile;
use Database\Factories\Catalogue\SupplierFactory;
use Database\Factories\Catalogue\SupplierPapersOnFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Str;
use Tests\Support\FakeS3;
use Tests\Support\OnSale;
use Tests\Support\StaffConsole;

/*
 * The start of the visibility suite (AD-13): no route outside the staff
 * console returns Supplier data. No route there is answered by the module
 * that holds it, and what each one that can be asked for answers says
 * nothing of a Supplier. The same holds for the prices worked out from a
 * Supplier's cost, the VAT rate and what a waiting change would do to them,
 * and for Pricing, which answers them. Later stories add their surfaces' own checks.
 */
uses(RefreshDatabase::class);

afterEach(fn () => app(Clock::class)->reset());

/** @return list<Route> every route outside /console */
function routesOutsideConsole(): array
{
    return array_values(array_filter(
        Routes::getRoutes()->getRoutes(),
        fn (Route $route): bool => $route->uri() !== 'console' && ! str_starts_with($route->uri(), 'console/'),
    ));
}

it('has no route outside /console answered by the module that holds Suppliers', function () {
    $routes = routesOutsideConsole();
    $catalogue = array_filter($routes, fn (Route $route): bool => str_starts_with(ltrim($route->getActionName(), '\\'), 'App\\Modules\\Catalogue\\'));
    $named = array_filter($routes, fn (Route $route): bool => Str::contains($route->uri().' '.$route->getName(), ['supplier', 'paper', 'evidence', 'bank'], ignoreCase: true));

    expect($routes)->not->toBe([])
        ->and(array_map(fn (Route $route): string => $route->uri(), $catalogue))->toBe([])
        ->and(array_map(fn (Route $route): string => $route->uri(), $named))->toBe([]);
});

it('has no route outside /console answered by Pricing, or named after a price, a markup or the VAT rate', function () {
    $routes = array_filter(routesOutsideConsole(), fn (Route $route): bool => str_starts_with(ltrim($route->getActionName(), '\\'), 'App\\Modules\\Pricing\\')
        || Str::contains($route->uri().' '.$route->getName(), ['price', 'pricing', 'vat', 'markup', 'platform-rate'], ignoreCase: true));

    expect(array_map(fn (Route $route): string => $route->uri(), $routes))->toBe([]);
});

it('keeps every Supplier route behind the console\'s sign-in', function () {
    $routes = array_filter(Routes::getRoutes()->getRoutes(), fn (Route $route): bool => str_contains($route->uri(), 'supplier'));

    expect(count($routes))->toBeGreaterThanOrEqual(7);

    foreach ($routes as $route) {
        expect($route->uri())->toStartWith('console/')
            ->and(collect($route->gatherMiddleware())->contains(fn (mixed $middleware): bool => is_string($middleware) && str_contains($middleware, 'Authenticate')))->toBeTrue($route->uri());
    }
});

it('says nothing of a Supplier on any page outside /console, signed in or out', function (bool $signedIn) {
    $this->withoutVite();
    // As in production: a debug page quotes this test's own source.
    config(['app.debug' => false]);
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    StaffConsole::useConsole();
    $admin = StaffConsole::admin();
    FakeS3::install();
    $supplier = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE);
    $paper = SupplierPapersOnFile::add($admin, $supplier->id, PaperType::DistributorLetter, ['name' => 'Zebrafinch Optics']);
    $finance = StaffConsole::active($admin, StaffRole::Finance, 'Dayo Finance');
    SupplierBankDetailsOnFile::inForce($admin, $finance, $supplier->id);
    SupplierBankDetailsOnFile::ask($admin, $supplier->id, SupplierBankDetailsOnFile::DOLLARS);
    $bank = [...array_values(array_diff_key(SupplierBankDetailsOnFile::NAIRA, ['currency' => 1])), ...array_values(array_diff_key(SupplierBankDetailsOnFile::DOLLARS, ['currency' => 1])), 'ending in'];
    // A priced Product, and a VAT change waiting: USD 100 at 25% and ₦1,330, with 7.5% VAT, then 10%.
    app(SetPlatformRate::class)->handle($admin, '1,330', 'Our bank', '0', 'The first rate', true);
    app(ApproveSupplierWithReason::class)->handle($admin, $supplier->id, 'Its papers are on their way');
    $product = OnSale::product($admin, 'NVR-0001', '100');
    app(RequestVatRateChange::class)->handle($admin, '10', 'The Finance Act');
    expect(app(Products::class)->find($product)?->price?->sellingWords())->toBe('₦178,718.75, VAT included');
    $prices = ['178,718.75', '178718.75', '182,875.00', '182875', '166,250.00', '125.00', 'VAT', 'Wholesale Price', 'Selling Price'];
    $row = app(SupplierPapers::class)->find($supplier->id, $paper) ?? throw new LogicException('The paper is not on file.');

    if ($signedIn) {
        StaffConsole::signIn($this, $admin);
    }

    $asked = 0;

    foreach (routesOutsideConsole() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }

        $address = '/'.preg_replace('/\{[^}]+\}/', $supplier->id, $route->uri());
        $response = $this->get($address);
        $answer = $response->baseResponse->getContent();
        $asked++;

        foreach (['Northgate', 'RC 1234567', '12345678-0001', 'northgate.example', 'Full chargeback', 'Zebrafinch', $paper, $row->uploadId, PaperEvidence::PREFIX, ...$bank, ...$prices] as $value) {
            expect((string) $answer)->not->toContain($value, $address);
        }
    }

    expect($asked)->toBeGreaterThan(0);
})->with([false, true]);
