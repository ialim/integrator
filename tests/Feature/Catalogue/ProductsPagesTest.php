<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Filament\ProductPage;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-11-21T09:00:00Z');
    StaffConsole::useConsole();
});

afterEach(fn () => app(Clock::class)->reset());

/**
 * The founder's Admin, an Operations member, an IP cameras range and a draft CAM-0415.
 *
 * @return array{0: mixed, 1: mixed, 2: string, 3: string}
 */
function productPagesSetUp(): array
{
    $admin = StaffConsole::admin();
    $operations = StaffConsole::active($admin, StaffRole::Operations, 'Chika Operations');
    $range = app(CreateProductRange::class)->handle($admin, 'IP cameras', 'ncc_type_approval')->id;
    $product = app(CreateProduct::class)->handle($operations, ['sku' => 'CAM-0415', 'name' => '8MP PoE bullet camera', 'product_range_id' => $range])->id;

    return [$admin, $operations, $range, $product];
}

/** The console's page guard, refusing one capability to whoever is signed in. */
function denyProductCapability(string $denied): void
{
    $real = app(ConsolePageGuard::class);
    app()->instance(ConsolePageGuard::class, new class($real, $denied) implements ConsolePageGuard
    {
        public function __construct(private readonly ConsolePageGuard $real, private readonly string $denied) {}

        public function allows(string $capability): bool
        {
            return $capability !== $this->denied && $this->real->allows($capability);
        }

        public function refusal(string $pageTitle, string $capability): string
        {
            return $this->real->refusal($pageTitle, $capability);
        }

        public function markRefused(): void
        {
            $this->real->markRefused();
        }
    });
}

it('lists Products first in the Catalogue group: SKU, Product, Brand, Model, Status and Active supplier, with "Add a product"', function () {
    [, $operations] = productPagesSetUp();
    StaffConsole::signIn($this, $operations);

    $html = $this->get('/console/products')->assertOk()->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('data-group-label="Catalogue"')
        ->and($html)->toContain('<th scope="col">Brand</th>')
        ->and($html)->toContain('<th scope="col">Model</th>')
        ->and($html)->toContain('<th scope="col">Active supplier</th>')
        ->and($html)->not->toContain('<th scope="col">Range</th>')
        ->and($html)->toContain('CAM-0415')
        ->and($html)->toContain('8MP PoE bullet camera')
        ->and($html)->toContain('Draft')
        ->and($html)->toContain('1 of 6 clear')
        ->and($html)->toContain('None yet')
        ->and($html)->toContain('Add a product')
        ->and($html)->toContain('/console/products/new');
});

it('shows Finance the list and a Product read-only: no add, no form, no buttons', function () {
    [$admin, , , $product] = productPagesSetUp();
    StaffConsole::signIn($this, StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance'));

    $this->get('/console/products')->assertOk()->assertSee('CAM-0415')->assertDontSee('Add a product');

    $this->get("/console/products/{$product}")->assertOk()
        ->assertSee('CAM-0415 · 8MP PoE bullet camera')
        ->assertSee('Not answered')
        ->assertDontSee('Save the draft')
        ->assertDontSee('Set a cost…')
        ->assertDontSee('data-product-form><section', false);

    $this->get('/console/products/new')->assertForbidden()->assertSee('Not part of your role');
});

it('shows the form as Operations: five sections, needed and Optional in words, nothing preselected', function () {
    [, $operations, , $product] = productPagesSetUp();
    StaffConsole::signIn($this, $operations);

    $html = $this->get("/console/products/{$product}")->assertOk()->getContent();

    foreach (ProductPage::SECTIONS as $heading) {
        expect($html)->toContain('>'.$heading.'</h2>');
    }

    expect($html)->toContain('Is it serialised? <span class="console-field-need">needed</span>')
        ->and($html)->toContain('Warranty Period, in months <span class="console-field-need">needed, or None</span>')
        ->and($html)->toContain('Compliance reference <span class="console-field-need">needed for this range</span>')
        ->and($html)->toContain('Serial format <span class="console-field-need">Optional</span>')
        ->and($html)->toContain('30 days usual')
        ->and($html)->toContain('id="product-is_special_order-yes"')
        ->and($html)->not->toMatch('/id="product-is_[a-z_]+-(yes|no)"[^>]*checked/')
        ->and($html)->toContain('25%, from IP cameras')
        ->and($html)->toContain('None yet')
        ->and($html)->toContain(ProductPage::ADMIN_SETS_THIS)
        ->and($html)->toContain('id="fi-main-content"');
});

it('creates a draft from the full-page form and opens it', function () {
    [, $operations, $range] = productPagesSetUp();
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => ProductPage::NEW])
        ->set('data.sku', 'NVR-0208')
        ->set('data.name', '8-channel PoE NVR')
        ->set('data.product_range_id', $range)
        ->set('data.is_serialised', 'yes')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $created = collect(app(Products::class)->list())->firstWhere('sku', 'NVR-0208');
    expect($created)->not->toBeNull()
        ->and(app(Products::class)->find($created->id)?->detail('is_serialised'))->toBeTrue();
});

it('keeps every typed value when a save fails, with each error beside its field and in the summary', function () {
    [, $operations] = productPagesSetUp();
    $this->actingAs($operations, 'staff');

    $page = Livewire::test(ProductPage::class, ['product' => ProductPage::NEW])
        ->set('data.sku', 'cam-0415')
        ->set('data.brand', 'Northgate')
        ->set('data.pack_size', '0')
        ->set('data.warranty_months', '24')
        ->set('data.warranty_none', true)
        ->call('save')
        ->assertHasErrors(['data.sku', 'data.name', 'data.product_range_id', 'data.pack_size', 'data.warranty_months'])
        ->assertSet('data.brand', 'Northgate')
        ->assertSet('data.pack_size', '0')
        ->assertSet('data.sku', 'cam-0415')
        ->assertSet('failedSaves', 1)
        ->assertSee('There are 5 problems. Nothing was saved.')
        ->assertSee('CAM-0415 is already used by 8MP PoE bullet camera.')
        ->assertSee('Open CAM-0415')
        ->assertSee('href="#product-pack_size"', false)
        ->assertSee('Give the Warranty Period in months or tick None, not both.');

    expect(array_column($page->instance()->errorSummary(), 'target'))->toBe([
        'product-sku', 'product-name', 'product-product_range_id', 'product-pack_size', 'product-warranty_months',
    ])->and(DB::table('products')->count())->toBe(1);
});

it('refuses a changed SKU from the page and leaves it unchanged', function () {
    [, $operations, , $product] = productPagesSetUp();
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $product])
        ->set('data.sku', 'CAM-0416')
        ->set('data.brand', 'Northgate')
        ->call('save')
        ->assertHasErrors(['data.sku' => 'A SKU cannot change once saved.'])
        ->assertSet('data.brand', 'Northgate');

    expect(app(Products::class)->find($product)?->sku)->toBe('CAM-0415');
});

it('saves an edit and says so, and says when nothing changed', function () {
    [, $operations, , $product] = productPagesSetUp();
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $product])
        ->set('data.brand', 'Northgate')
        ->set('data.is_special_order', 'no')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Saved the draft of CAM-0415.')
        ->call('save')
        ->assertSet('notice', 'Nothing was changed: every field is as it was.');

    expect(app(Products::class)->find($product)?->detail('is_special_order'))->toBeFalse();
});

it('sets a Supplier Cost from the dialog, refuses zero beside the field, and needs a reason to change it', function () {
    [$admin, $operations, , $product] = productPagesSetUp();
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $product])
        ->callAction('setCost', data: ['supplier_id' => $northgate, 'cost_usd' => '0'])
        ->assertHasActionErrors(['cost_usd']);

    Livewire::test(ProductPage::class, ['product' => $product])
        ->callAction('setCost', data: ['supplier_id' => $northgate, 'cost_usd' => '55.00'])
        ->assertHasNoActionErrors()
        ->assertSet('notice', 'Set the cost from Northgate Distribution Ltd to USD 55.00.')
        ->assertSee('USD 55.00')
        ->assertSee('Sat 21 Nov');

    Livewire::test(ProductPage::class, ['product' => $product])
        ->callAction('setCost', data: ['supplier_id' => $northgate, 'cost_usd' => '57'])
        ->assertHasActionErrors(['reason']);
});

it('refuses a markup or an Active Supplier sent from the page, in words, and saves nothing', function () {
    [, $operations, , $product] = productPagesSetUp();
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $product])
        ->set('data.brand', 'Northgate')
        ->set('data.markup', '30')
        ->call('save')
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('The Platform Markup is set by an Admin');

    expect(app(Products::class)->find($product)?->detail('brand'))->toBeNull();
});

it('answers 404 for a Product that does not exist, and refuses a member without the capability in the same words', function () {
    [$admin, , , $product] = productPagesSetUp();
    StaffConsole::signIn($this, $admin);

    $this->get('/console/products/'.Id::generate())->assertNotFound();
    $this->get('/console/products/not-an-id')->assertNotFound();

    denyProductCapability(CatalogueCapabilities::VIEW_PRODUCTS);
    $known = $this->get('/console/products/'.$product);
    $unknown = $this->get('/console/products/019a0000-0000-7000-8000-000000000001');

    $known->assertForbidden()->assertSee('The Products page is for')->assertDontSee('CAM-0415')->assertDontSee('8MP PoE bullet camera');
    $unknown->assertForbidden()->assertSee('The Products page is for');
});

it('keeps Finance and Operations from the Supplier Cost dialog unless they hold the capability', function () {
    [$admin, $operations, , $product] = productPagesSetUp();
    $this->actingAs(StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance'), 'staff');

    Livewire::test(ProductPage::class, ['product' => $product])->assertActionHidden('setCost')->assertActionVisible('history');

    $this->actingAs($operations, 'staff');
    Livewire::test(ProductPage::class, ['product' => $product])->assertActionVisible('setCost');

    denyProductCapability(CatalogueCapabilities::RECORD_PRODUCTS);
    Livewire::test(ProductPage::class, ['product' => $product])->assertActionHidden('setCost')->assertActionVisible('history');
});

it('says live whether the compliance reference is needed, from the range chosen while adding a Product', function () {
    [$admin, $operations, $cameras] = productPagesSetUp();
    $cables = app(CreateProductRange::class)->handle($admin, 'Cables', 'none')->id;
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => ProductPage::NEW])
        ->set('data.product_range_id', $cameras)
        ->assertSeeHtml('Compliance reference <span class="console-field-need">needed for this range</span>')
        ->set('data.product_range_id', $cables)
        ->assertSeeHtml('Compliance reference <span class="console-field-need">Optional</span>')
        ->assertDontSeeHtml('needed for this range');
});

it('shows the History with the Supplier Cost changes and their reasons', function () {
    [$admin, $operations, , $product] = productPagesSetUp();
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    app(SetSupplierCost::class)->handle($operations, $product, $northgate, '55');
    app(SetSupplierCost::class)->handle($operations, $product, $northgate, '57', 'New price list');
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $product])
        ->mountAction('history')
        ->assertMountedActionModalSee('Supplier cost changed')
        ->assertMountedActionModalSee('Reason: New price list')
        ->assertMountedActionModalSee('Product created');
});

it('shows measures as typed, without the zeros the database pads them with, in the form and read-only', function () {
    [$admin, $operations, $range] = productPagesSetUp();
    $id = app(CreateProduct::class)->handle($operations, ['sku' => 'NVR-0208', 'name' => 'NVR', 'product_range_id' => $range, 'weight_kg' => '1.85', 'length_cm' => '30'])->id;
    $this->actingAs($operations, 'staff');

    Livewire::test(ProductPage::class, ['product' => $id])
        ->assertSet('data.weight_kg', '1.85')
        ->assertSet('data.length_cm', '30');

    $this->actingAs(StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance'), 'staff');
    Livewire::test(ProductPage::class, ['product' => $id])
        ->assertSee('1.85 kg')
        ->assertSee('30 cm')
        ->assertDontSee('1.850');
});

it('still draws the page adding a Product when the capability goes mid-session', function () {
    [, $operations] = productPagesSetUp();
    $this->actingAs($operations, 'staff');
    $page = Livewire::test(ProductPage::class, ['product' => ProductPage::NEW]);

    denyProductCapability(CatalogueCapabilities::RECORD_PRODUCTS);

    $page->call('$refresh')->assertOk()->assertDontSeeHtml('data-save-draft');
});
