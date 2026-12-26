<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\DiscontinueProduct;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\QuarantineProduct;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Filament\ProductPage;
use App\Modules\Catalogue\Filament\ProductsPage;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\ProductFactory;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    app(Clock::class)->set('2026-11-28T09:00:00Z');
    StaffConsole::useConsole();
});

afterEach(fn () => app(Clock::class)->reset());

/**
 * The founder's Admin, Operations and Finance, an IP cameras range,
 * Northgate (approved), a draft CAM-0415 with gaps and a complete draft
 * NVR-0208 with a cost of 55.00 from Northgate.
 *
 * @return array{admin: mixed, operations: mixed, finance: mixed, range: string, northgate: string, gaps: string, complete: string}
 */
function lifecyclePagesSetUp(): array
{
    $admin = StaffConsole::admin();
    $operations = StaffConsole::active($admin, StaffRole::Operations, 'Chika Operations');
    $finance = StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance');
    $range = app(CreateProductRange::class)->handle($admin, 'IP cameras', 'ncc_type_approval')->id;
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    app(ApproveSupplierWithReason::class)->handle($admin, $northgate, 'Its papers are on their way');
    $gaps = app(CreateProduct::class)->handle($operations, ['sku' => 'CAM-0415', 'name' => '8MP PoE bullet camera', 'brand' => 'Northgate', 'model' => 'BL8P', 'product_range_id' => $range])->id;
    $complete = app(CreateProduct::class)->handle($operations, [...ProductFactory::COMPLETE, 'compliance_reference' => 'NCC/TA/2026/0208', 'product_range_id' => $range])->id;
    app(SetSupplierCost::class)->handle($operations, $complete, $northgate, '55.00');

    return compact('admin', 'operations', 'finance', 'range', 'northgate', 'gaps', 'complete');
}

it('shows a draft\'s checklist in words and "Make it active" dashed and off with its focusable reason beside it', function () {
    $s = lifecyclePagesSetUp();
    StaffConsole::signIn($this, $s['operations']);

    $html = $this->get("/console/products/{$s['gaps']}")->assertOk()->getContent();

    expect($html)->toContain('<h3 id="product-go-live-heading" class="console-panel-heading">Before it can go live</h3>')
        ->and($html)->toContain('aria-labelledby="product-go-live-heading"')
        ->and($html)->toContain('1 of 6 clear')
        ->and($html)->toContain('A Warranty Period or None<span class="sr-only">:</span>')
        ->and($html)->toContain('Needs action: not given')
        ->and($html)->toMatch('/<button type="button" class="console-button-off" aria-disabled="true" aria-describedby="product-activate-why" data-activate-off>Make it active<\/button>/')
        ->and($html)->toContain('<p id="product-activate-why" class="console-off-reason" tabindex="0">Off because 5 lines need action:')
        ->and($html)->not->toContain('Discontinue…')
        ->and($html)->not->toContain('Quarantine…');
});

it('offers only the moves the status table allows from the Product\'s state', function () {
    $s = lifecyclePagesSetUp();
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $s['complete'], $s['northgate']);
    $this->actingAs($s['operations'], 'staff');

    $draft = Livewire::test(ProductPage::class, ['product' => $s['complete']]);
    $draft->assertActionVisible('makeActive')->assertActionHidden('discontinue')->assertActionHidden('quarantine')->assertActionHidden('release');
    expect($draft->instance()->offers('activate'))->toBeTrue()->and($draft->instance()->offers('discontinue'))->toBeFalse();

    app(MakeProductActive::class)->handle($s['operations'], $s['complete']);
    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->assertActionHidden('makeActive')->assertActionVisible('discontinue')->assertActionVisible('quarantine')->assertActionHidden('release');

    app(QuarantineProduct::class)->handle($s['operations'], $s['complete'], 'Held');
    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->assertActionHidden('quarantine')->assertActionVisible('release')->assertActionVisible('discontinue')
        ->assertSee('Reason given for quarantining it:')
        ->assertSee('Held');

    app(DiscontinueProduct::class)->handle($s['operations'], $s['complete'], 'Gone');
    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->assertActionHidden('makeActive')->assertActionHidden('discontinue')->assertActionHidden('quarantine')->assertActionHidden('release')
        ->assertActionHidden('setCost')
        ->assertDontSeeHtml('data-save-draft')
        ->assertDontSeeHtml('data-save-changes')
        ->assertSee('Discontinued');
});

it('makes a Product active from the page when every line is clear, and says so', function () {
    $s = lifecyclePagesSetUp();
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $s['complete'], $s['northgate']);
    $this->actingAs($s['operations'], 'staff');

    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->callAction('makeActive')
        ->assertSet('notice', 'NVR-0208 is now active and on sale.')
        ->assertSee('Active');

    expect(app(Products::class)->find($s['complete'])?->isActive())->toBeTrue();
});

it('lets an Admin set the first Active Supplier from the dialog, offering only approved Suppliers with a cost', function () {
    $s = lifecyclePagesSetUp();
    $brightwave = app(AddSupplier::class)->handle($s['admin'], ['legal_name' => 'Brightwave Wholesale Ltd'])->id;
    app(SetSupplierCost::class)->handle($s['operations'], $s['complete'], $brightwave, '50.00');
    $this->actingAs($s['admin'], 'staff');

    $page = Livewire::test(ProductPage::class, ['product' => $s['complete']])->assertActionVisible('setActiveSupplier');

    $page->callAction('setActiveSupplier', data: ['supplier_id' => $brightwave])
        ->assertHasActionErrors(['supplier_id']);

    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->callAction('setActiveSupplier', data: ['supplier_id' => $s['northgate']])
        ->assertHasNoActionErrors()
        ->assertSet('notice', 'Northgate Distribution Ltd is now the Active Supplier of NVR-0208.')
        ->assertActionHidden('setActiveSupplier');

    expect(app(Products::class)->find($s['complete'])?->activeSupplierName)->toBe('Northgate Distribution Ltd');
});

it('never offers Operations or Finance "Set the Active Supplier…", and shows Finance one line instead of the lifecycle buttons', function () {
    $s = lifecyclePagesSetUp();
    $this->actingAs($s['operations'], 'staff');
    Livewire::test(ProductPage::class, ['product' => $s['complete']])->assertActionHidden('setActiveSupplier');

    $this->actingAs($s['finance'], 'staff');
    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->assertActionHidden('setActiveSupplier')
        ->assertActionHidden('makeActive')
        ->assertSee(ProductPage::LIFECYCLE_ROLES)
        ->assertDontSeeHtml('data-activate-off');
});

it('asks for a reason in the discontinue, quarantine and release dialogs, refusing an empty one beside the field', function () {
    $s = lifecyclePagesSetUp();
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $s['complete'], $s['northgate']);
    app(MakeProductActive::class)->handle($s['operations'], $s['complete']);
    $this->actingAs($s['operations'], 'staff');

    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->callAction('discontinue', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->callAction('quarantine', data: ['reason' => 'Failed its power-on test'])
        ->assertHasNoActionErrors()
        ->assertSet('notice', 'NVR-0208 is quarantined and not on sale.')
        ->callAction('release', data: ['reason' => 'Replaced'])
        ->assertHasNoActionErrors()
        ->assertSet('notice', 'NVR-0208 is released from quarantine and on sale.')
        ->callAction('discontinue', data: ['reason' => 'The maker stopped it'])
        ->assertSet('notice', 'NVR-0208 is discontinued.');

    expect(app(Products::class)->find($s['complete'])?->isDiscontinued())->toBeTrue();
});

it('asks for a reason to edit an active Product, and refuses clearing its Warranty Period in the line\'s words', function () {
    $s = lifecyclePagesSetUp();
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $s['complete'], $s['northgate']);
    app(MakeProductActive::class)->handle($s['operations'], $s['complete']);
    $this->actingAs($s['operations'], 'staff');

    Livewire::test(ProductPage::class, ['product' => $s['complete']])
        ->assertSeeHtml('data-save-changes')
        ->assertSeeHtml('id="product-reason"')
        ->set('data.warranty_months', '')
        ->call('save')
        ->assertHasErrors(['data.warranty_months' => 'An active Product needs its Warranty Period.', 'data.reason'])
        ->assertSet('data.warranty_months', '')
        ->set('data.warranty_months', '12')
        ->set('data.reason', 'The maker shortened its warranty')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('notice', 'Saved the changes to NVR-0208, with your reason.');

    expect(app(Products::class)->find($s['complete'])?->detail('warranty_months'))->toBe(12);
});

it('filters the list by its chips with counts, and searches it, saying so when nothing matches', function () {
    $s = lifecyclePagesSetUp();
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $s['complete'], $s['northgate']);
    app(MakeProductActive::class)->handle($s['operations'], $s['complete']);
    app(QuarantineProduct::class)->handle($s['operations'], $s['complete'], 'Held');
    $this->actingAs($s['finance'], 'staff');

    Livewire::test(ProductsPage::class)
        ->assertSee('1 draft, 1 active, 1 quarantined. A draft, a quarantined and a discontinued Product are not on sale.')
        ->assertSeeHtml('role="status" aria-live="polite" data-results-status>All: 2 Products shown.</p>')
        ->assertSee('All · 2')
        ->assertSee('Needs attention · 1')
        ->assertSee('Drafts · 1')
        ->assertSee('Discontinued · 0')
        ->assertSee('Quarantined, not on sale')
        ->set('chip', Products::DRAFTS)
        ->assertSee('CAM-0415')
        ->assertDontSee('NVR-0208')
        ->assertSee('1 of 6 clear')
        ->assertSee('Drafts: 1 Product shown.')
        ->set('chip', Products::ALL)
        ->set('search', 'CAM-0145')
        ->assertSeeInOrder(['matching "CAM-0145"', 'CAM-0415'])
        ->assertSee('1 Product matches "CAM-0145".')
        ->assertDontSee('NVR-0208')
        ->set('search', 'router')
        ->assertSee('No Products match "router".');
});
