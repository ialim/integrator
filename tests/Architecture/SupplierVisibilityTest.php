<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Papers\PaperEvidence;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\Queries\SupplierPapers;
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
use Tests\Support\StaffConsole;

/*
 * The start of the visibility suite (AD-13): no route outside the staff
 * console returns Supplier data. No route there is answered by the module
 * that holds it, and what each one that can be asked for answers says
 * nothing of a Supplier. Later stories add their surfaces' own checks.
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

        foreach (['Northgate', 'RC 1234567', '12345678-0001', 'northgate.example', 'Full chargeback', 'Zebrafinch', $paper, $row->uploadId, PaperEvidence::PREFIX, ...$bank] as $value) {
            expect((string) $answer)->not->toContain($value, $address);
        }
    }

    expect($asked)->toBeGreaterThan(0);
})->with([false, true]);
