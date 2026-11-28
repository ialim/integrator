<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\EditProduct;
use App\Modules\Catalogue\Actions\InvalidProductDetails;
use App\Modules\Catalogue\Actions\RetireProductRange;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Actions\UsdAmount;
use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Locks\LockProductRange;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Queries\ProductRanges;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockRegistry;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(fn () => app(Clock::class)->set('2026-11-21T09:00:00Z'));

afterEach(function () {
    app(Clock::class)->reset();
    Product::flushEventListeners();
});

/**
 * @param  Closure(): mixed  $call
 */
function productRefusal(Closure $call): InvalidProductDetails
{
    try {
        $call();
    } catch (InvalidProductDetails $e) {
        return $e;
    }

    throw new LogicException('The call was not refused.');
}

/**
 * The founder's Admin, an Operations member, and an IP cameras range (NCC type approval).
 *
 * @return array{0: mixed, 1: mixed, 2: string}
 */
function productSetUp(): array
{
    $admin = StaffConsole::admin();
    $operations = StaffConsole::active($admin, StaffRole::Operations, 'Chika Operations');
    $range = app(CreateProductRange::class)->handle($admin, 'IP cameras', 'ncc_type_approval');

    return [$admin, $operations, $range->id];
}

function draftProduct(mixed $actor, string $rangeId, array $details = []): string
{
    return app(CreateProduct::class)->handle($actor, ['sku' => 'CAM-0415', 'name' => '8MP PoE bullet camera', 'product_range_id' => $rangeId, ...$details])->id;
}

it('creates a draft from a SKU, a name and an active range, every other field missing, audited', function () {
    [, $operations, $range] = productSetUp();

    $product = app(CreateProduct::class)->handle($operations, ['sku' => ' CAM-0415 ', 'name' => '  8MP  PoE bullet camera ', 'product_range_id' => $range]);

    expect($product->sku)->toBe('CAM-0415')
        ->and($product->name)->toBe('8MP PoE bullet camera')
        ->and($product->statusLabel)->toBe('Draft')
        ->and($product->rangeName)->toBe('IP cameras')
        ->and($product->complianceNeeded)->toBeTrue()
        ->and($product->complianceLabel)->toBe('NCC type approval')
        ->and($product->detail('brand'))->toBeNull()
        ->and($product->detail('is_serialised'))->toBeNull()
        ->and($product->detail('is_special_order'))->toBeNull()
        ->and($product->detail('warranty_none'))->toBeFalse()
        ->and($product->costs)->toBe([]);

    $audit = app(AuditTrail::class)->forSubject('products', $product->id);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('catalogue.product_created')
        ->and($audit[0]->actorId)->toBe($operations->id)
        ->and($audit[0]->changes['sku'])->toEqual(['from' => null, 'to' => 'CAM-0415']);
});

it('lists every missing SKU, name and range at once, each beside its field, and saves nothing', function () {
    [, $operations] = productSetUp();

    $refusal = productRefusal(fn () => app(CreateProduct::class)->handle($operations, ['brand' => 'Northgate', 'pack_size' => '0']));

    expect($refusal->errors)->toBe([
        'sku' => 'Enter the SKU, like CAM-0415.',
        'name' => 'Enter the Product\'s name.',
        'product_range_id' => 'Choose the Product Range.',
        'pack_size' => 'Enter the pack size as a whole number, 1 or more.',
    ])->and($refusal->field)->toBe('sku')
        ->and(DB::table('products')->count())->toBe(0);
});

it('refuses a SKU already in use, whatever its case, naming and linking the Product that holds it', function () {
    [, $operations, $range] = productSetUp();
    $held = draftProduct($operations, $range);

    $refusal = productRefusal(fn () => app(CreateProduct::class)->handle($operations, ['sku' => 'cam-0415', 'name' => 'Another', 'product_range_id' => $range]));

    expect($refusal->errors)->toBe(['sku' => 'CAM-0415 is already used by 8MP PoE bullet camera.'])
        ->and($refusal->takenBy)->toBe($held)
        ->and(DB::table('products')->count())->toBe(1);
});

it('refuses a duplicate SKU in the database too, and in the same words when it is taken at the same moment', function () {
    [, $operations, $range] = productSetUp();
    $insert = fn (string $sku) => DB::transaction(fn () => DB::table('products')->insert([
        'id' => Id::generate(), 'sku' => $sku, 'name' => 'Raw', 'product_range_id' => $range, 'status' => 'draft',
    ]));
    $insert('NVR-0208');

    expect(fn () => $insert('nvr-0208'))->toThrow(QueryException::class);

    Product::creating(fn () => $insert('SWT-0108'));
    $refusal = productRefusal(fn () => app(CreateProduct::class)->handle($operations, ['sku' => 'swt-0108', 'name' => 'Switch', 'product_range_id' => $range]));

    // The competing row went with the rolled-back transaction, so it is not named.
    expect($refusal->errors)->toBe(['sku' => 'swt-0108 is already used by another Product.']);
});

it('names and links the Product holding a SKU taken at the same moment when that Product stays', function () {
    [, $operations, $range] = productSetUp();
    $rival = Id::generate();
    $insert = fn () => DB::table('products')->insert([
        'id' => $rival, 'sku' => 'SWT-0108', 'name' => 'Rival switch', 'product_range_id' => $range, 'status' => 'draft',
    ]);
    Product::creating(fn () => $insert());
    // The rival's transaction committed: its row is still there after this one rolls back.
    $kept = false;
    Event::listen(TransactionRolledBack::class, function () use (&$kept, $insert): void {
        if (! $kept) {
            $kept = true;
            $insert();
        }
    });

    $refusal = productRefusal(fn () => app(CreateProduct::class)->handle($operations, ['sku' => 'swt-0108', 'name' => 'Switch', 'product_range_id' => $range]));

    expect($refusal->errors)->toBe(['sku' => 'SWT-0108 is already used by Rival switch.'])
        ->and($refusal->takenBy)->toBe($rival);
});

it('holds the range lock while a Product joins it', function () {
    [, $operations, $range] = productSetUp();
    $held = null;
    Product::creating(function () use (&$held, $range): void {
        $held = app(LockRegistry::class)->isHeld(LockProductRange::ROOT, $range);
    });

    draftProduct($operations, $range);

    expect($held)->toBeTrue();
});

it('holds the Product lock on an edit, and both ranges\' locks on a move', function () {
    [$admin, $operations, $range] = productSetUp();
    $recorders = app(CreateProductRange::class)->handle($admin, 'Recorders', 'none')->id;
    $id = draftProduct($operations, $range);
    $held = [];
    Product::updating(function () use (&$held, $id, $range, $recorders): void {
        $locks = app(LockRegistry::class);
        $held[] = [$locks->isHeld(LockProduct::ROOT, $id), $locks->isHeld(LockProductRange::ROOT, $range), $locks->isHeld(LockProductRange::ROOT, $recorders)];
    });

    app(EditProduct::class)->handle($operations, $id, ['brand' => 'Northgate']);
    app(EditProduct::class)->handle($operations, $id, ['product_range_id' => $recorders]);

    expect($held)->toBe([[true, false, false], [true, true, true]]);
});

it('refuses an edit when the Product was moved to another range meanwhile, even one re-sending its old range', function () {
    [$admin, $operations, $range] = productSetUp();
    $recorders = app(CreateProductRange::class)->handle($admin, 'Recorders', 'none')->id;
    $id = draftProduct($operations, $range);
    // Another edit moves it to Recorders after this one read it, before this one locks it.
    $moved = false;
    Product::retrieved(function () use (&$moved, $id, $recorders): void {
        if (! $moved) {
            $moved = true;
            DB::table('products')->where('id', $id)->update(['product_range_id' => $recorders]);
        }
    });

    expect(fn () => app(EditProduct::class)->handle($operations, $id, ['product_range_id' => $range, 'brand' => 'Northgate']))
        ->toThrow(TransitionRefused::class, 'CAM-0415 was moved to another range while you were editing. Reload it and try again. Nothing was saved.');

    // Nothing of this edit was saved (the simulated move went with its transaction).
    expect(DB::table('products')->where('id', $id)->value('brand'))->toBeNull();
});

it('refuses a change of SKU in the Action and in the database, and leaves it unchanged', function () {
    [, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);

    $refusal = productRefusal(fn () => app(EditProduct::class)->handle($operations, $id, ['sku' => 'CAM-0416', 'brand' => 'Northgate']));

    expect($refusal->errors)->toBe(['sku' => 'A SKU cannot change once saved.'])
        ->and(fn () => DB::transaction(fn () => DB::table('products')->where('id', $id)->update(['sku' => 'CAM-0416'])))->toThrow(QueryException::class, 'A SKU cannot change once saved.')
        ->and(app(Products::class)->find($id)?->sku)->toBe('CAM-0415')
        ->and(app(Products::class)->find($id)?->detail('brand'))->toBeNull();

    // The SKU as it is, given again, is no change.
    expect(app(EditProduct::class)->handle($operations, $id, ['sku' => 'CAM-0415', 'brand' => 'Northgate'])->detail('brand'))->toBe('Northgate');
});

it('edits a draft without a reason, audits only what changed, and refuses a save that changes nothing', function () {
    [, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);

    $product = app(EditProduct::class)->handle($operations, $id, [
        'brand' => 'Northgate', 'model' => 'BL8P', 'unit_of_measure' => 'each', 'pack_size' => '1',
        'weight_kg' => '0.85', 'length_cm' => '21.5', 'width_cm' => '8', 'height_cm' => '8',
        'is_serialised' => 'yes', 'serial_format' => 'NG-########', 'warranty_months' => '24', 'warranty_none' => false,
        'doa_window_days' => '30', 'compliance_reference' => 'NCC/TA/2026/0415',
        'is_special_order' => 'no', 'is_end_of_life' => 'no', 'is_refurbished_or_demo' => false, 'is_software_or_licence' => 'no',
        'description' => 'An 8MP bullet camera.', 'lead_time_days' => '0',
    ]);

    expect($product->detail('weight_kg'))->toBe('0.850')
        ->and($product->detail('length_cm'))->toBe('21.5')
        ->and($product->detail('is_serialised'))->toBeTrue()
        ->and($product->detail('is_refurbished_or_demo'))->toBeFalse()
        ->and($product->detail('warranty_months'))->toBe(24)
        ->and($product->detail('lead_time_days'))->toBe(0);

    $audit = app(AuditTrail::class)->forSubject('products', $id);
    expect($audit[1]->action)->toBe('catalogue.product_edited')
        ->and($audit[1]->changes)->not->toHaveKey('reason')
        ->and($audit[1]->changes['weight_kg'])->toEqual(['from' => null, 'to' => '0.850']);

    expect(productRefusal(fn () => app(EditProduct::class)->handle($operations, $id, ['brand' => 'Northgate', 'weight_kg' => '0.850']))->field)
        ->toBe(InvalidProductDetails::NOTHING)
        ->and(app(AuditTrail::class)->forSubject('products', $id))->toHaveCount(2);
});

it('refuses a Warranty Period in months with None ticked too, beside the Warranty Period', function () {
    [, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range, ['warranty_none' => true]);

    expect(productRefusal(fn () => app(EditProduct::class)->handle($operations, $id, ['warranty_months' => '24']))->errors)
        ->toBe(['warranty_months' => 'Give the Warranty Period in months or tick None, not both.'])
        ->and(productRefusal(fn () => draftProduct($operations, $range, ['sku' => 'CAM-1', 'warranty_months' => '24', 'warranty_none' => true]))->field)->toBe('warranty_months')
        ->and(app(EditProduct::class)->handle($operations, $id, ['warranty_months' => '12', 'warranty_none' => false])->detail('warranty_months'))->toBe(12)
        ->and(fn () => DB::transaction(fn () => DB::table('products')->where('id', $id)->update(['warranty_none' => true])))->toThrow(QueryException::class);
});

it('refuses each measure of zero or below, and a window or Lead Time out of range, beside its field', function (string $field, string $value) {
    [, $operations, $range] = productSetUp();

    expect(productRefusal(fn () => draftProduct($operations, $range, [$field => $value]))->field)->toBe($field);
})->with([
    ['pack_size', '0'], ['pack_size', '1.5'], ['weight_kg', '0'], ['weight_kg', '-1'], ['weight_kg', '1.2345'],
    ['length_cm', '0.0'], ['width_cm', '12.25'], ['height_cm', 'tall'], ['doa_window_days', '0'], ['doa_window_days', '10000'],
    ['lead_time_days', '-1'], ['warranty_months', '0'], ['is_serialised', 'maybe'], ['unit_of_measure', 'bucket'], ['sku', 'CAM 0415'],
]);

it('refuses the measures, the window and Lead Time outside their limits in the database too', function (array $row) {
    [, , $range] = productSetUp();

    expect(fn () => DB::transaction(fn () => DB::table('products')->insert([
        'id' => Id::generate(), 'sku' => 'RAW-1', 'name' => 'Raw', 'product_range_id' => $range, 'status' => 'draft', ...$row,
    ])))->toThrow(QueryException::class);
})->with([
    [['weight_kg' => 0]], [['pack_size' => 0]], [['pack_size' => 100000]], [['length_cm' => 0]], [['width_cm' => 0]], [['height_cm' => 0]],
    [['doa_window_days' => 0]], [['lead_time_days' => -1]],
    [['warranty_months' => 0]], [['unit_of_measure' => 'bucket']], [['status' => 'active']], [['sku' => ' RAW-2']],
]);

it('refuses a retired range for a new Product and for a move, beside the range', function () {
    [$admin, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);
    $old = app(CreateProductRange::class)->handle($admin, 'Old cameras', 'none');
    app(RetireProductRange::class)->handle($admin, $old->id, 'No longer sold');

    expect(productRefusal(fn () => draftProduct($operations, $old->id, ['sku' => 'CAM-0001']))->errors)
        ->toBe(['product_range_id' => 'Old cameras is retired, so it takes no new Products. Choose an active range.'])
        ->and(productRefusal(fn () => app(EditProduct::class)->handle($operations, $id, ['product_range_id' => $old->id]))->field)->toBe('product_range_id')
        ->and(productRefusal(fn () => app(EditProduct::class)->handle($operations, $id, ['product_range_id' => Id::generate()]))->field)->toBe('product_range_id')
        ->and(app(Products::class)->find($id)?->rangeName)->toBe('IP cameras');
});

it('moves a Product to another active range, and counts Products per range', function () {
    [$admin, $operations, $range] = productSetUp();
    $recorders = app(CreateProductRange::class)->handle($admin, 'Recorders', 'none');
    $id = draftProduct($operations, $range);
    draftProduct($operations, $range, ['sku' => 'CAM-0412', 'name' => '4MP PoE dome camera']);

    $moved = app(EditProduct::class)->handle($operations, $id, ['product_range_id' => $recorders->id]);

    expect($moved->rangeName)->toBe('Recorders')
        ->and($moved->complianceNeeded)->toBeFalse()
        ->and(app(ProductRanges::class)->productCount($range))->toBe(1)
        ->and(app(ProductRanges::class)->find($recorders->id)?->productCount)->toBe(1);
});

it('refuses to retire a range holding Products, through the Action, and changes nothing', function () {
    [$admin, $operations, $range] = productSetUp();
    draftProduct($operations, $range);
    draftProduct($operations, $range, ['sku' => 'CAM-0412']);
    draftProduct($operations, $range, ['sku' => 'CAM-0399']);

    expect(fn () => app(RetireProductRange::class)->handle($admin, $range, 'Tidying up'))
        ->toThrow(TransitionRefused::class, 'Move its 3 Products to another range first.')
        ->and(app(ProductRanges::class)->find($range)?->isRetired)->toBeFalse();
});

it('stores a Supplier Cost to four places with today\'s date in West Africa Time, audited, and counts it for the Supplier', function () {
    [$admin, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    app(Clock::class)->set('2026-11-21T23:30:00Z');

    $product = app(SetSupplierCost::class)->handle($operations, $id, $northgate, 'USD 55.00');

    expect(DB::table('supplier_costs')->value('cost_usd'))->toBe('55.0000')
        ->and($product->costs)->toHaveCount(1)
        ->and($product->costs[0]->words())->toBe('USD 55.00')
        ->and($product->costs[0]->supplierName)->toBe('Northgate Distribution Ltd')
        ->and($product->costs[0]->setOn->format('Y-m-d'))->toBe('2026-11-22')
        ->and($product->costs[0]->isActive)->toBeFalse()
        ->and($product->activeSupplierWords())->toBe('None yet')
        ->and(app(Suppliers::class)->find($northgate)?->productCount)->toBe(1);

    $audit = app(AuditTrail::class)->forSubject('supplier_costs', $product->costs[0]->id);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('catalogue.supplier_cost_set')
        ->and($audit[0]->changes['cost_usd'])->toEqual(['from' => null, 'to' => '55.0000'])
        ->and($audit[0]->changes['supplier'])->toBe('Northgate Distribution Ltd')
        ->and($audit[0]->changes)->not->toHaveKey('reason');
});

it('needs a reason for a later change to a Supplier Cost, keeps it in the audit row, and keeps one current cost per Supplier', function () {
    [$admin, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    app(SetSupplierCost::class)->handle($operations, $id, $northgate, '55');

    expect(productRefusal(fn () => app(SetSupplierCost::class)->handle($operations, $id, $northgate, '57.5'))->field)->toBe('reason')
        ->and(productRefusal(fn () => app(SetSupplierCost::class)->handle($operations, $id, $northgate, '55.00', 'Same'))->field)->toBe('cost_usd');

    app(Clock::class)->set('2026-11-25T09:00:00Z');
    $product = app(SetSupplierCost::class)->handle($operations, $id, $northgate, '57.5', 'New price list from 25 November');

    expect($product->costs)->toHaveCount(1)
        ->and($product->costs[0]->words())->toBe('USD 57.50')
        ->and($product->costs[0]->setOn->format('Y-m-d'))->toBe('2026-11-25');

    $audit = app(AuditTrail::class)->forSubject('supplier_costs', $product->costs[0]->id);
    expect($audit)->toHaveCount(2)
        ->and($audit[1]->action)->toBe('catalogue.supplier_cost_changed')
        ->and($audit[1]->changes['cost_usd'])->toEqual(['from' => '55.0000', 'to' => '57.5000'])
        ->and($audit[1]->changes['reason'])->toBe('New price list from 25 November');
});

it('refuses a Supplier Cost of zero or below, or not a number, in words, and in the database too', function (string $cost, string $words) {
    [$admin, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;

    expect(productRefusal(fn () => app(SetSupplierCost::class)->handle($operations, $id, $northgate, $cost))->errors)->toBe(['cost_usd' => $words])
        ->and(fn () => DB::transaction(fn () => DB::table('supplier_costs')->insert([
            'id' => Id::generate(), 'product_id' => $id, 'supplier_id' => $northgate, 'cost_usd' => '0', 'set_on' => '2026-11-21',
        ])))->toThrow(QueryException::class)
        ->and(DB::table('supplier_costs')->count())->toBe(0);
})->with([
    ['0', 'A Supplier Cost must be above zero.'],
    ['0.00', 'A Supplier Cost must be above zero.'],
    ['-5', 'A Supplier Cost must be above zero.'],
    ['fifty', 'Enter the cost in US dollars, like 55 or 55.00.'],
    ['55.12345', 'Use at most four decimal places, like 55.1234.'],
]);

it('reads typed USD amounts without floats and words them back', function () {
    expect(UsdAmount::parse('55'))->toBe('55.0000')
        ->and(UsdAmount::parse('USD 1,234.5'))->toBe('1234.5000')
        ->and(UsdAmount::parse('$0.0001'))->toBe('0.0001')
        ->and(UsdAmount::parse('9999999999.9999'))->toBe('9999999999.9999')
        ->and(UsdAmount::words('1234.5000'))->toBe('USD 1,234.50')
        ->and(UsdAmount::words('55.1234'))->toBe('USD 55.1234')
        ->and(fn () => UsdAmount::parse('10000000000'))->toThrow(InvalidProductDetails::class)
        ->and(fn () => UsdAmount::parse('12,34'))->toThrow(InvalidProductDetails::class);
});

it('refuses a Supplier that is not recorded beside the Supplier field', function () {
    [, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);

    expect(productRefusal(fn () => app(SetSupplierCost::class)->handle($operations, $id, Id::generate(), '55'))->field)->toBe('supplier_id')
        ->and(productRefusal(fn () => app(SetSupplierCost::class)->handle($operations, $id, 'not-an-id', '55'))->field)->toBe('supplier_id');
});

it('refuses a markup or an Active Supplier passed to any Product Action, in words, and saves nothing', function (string $field) {
    [$admin, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    $before = DB::table('audit_entries')->count();

    foreach ([$operations, $admin] as $actor) {
        $create = productRefusal(fn () => app(CreateProduct::class)->handle($actor, ['sku' => 'CAM-9', 'name' => 'X', 'product_range_id' => $range, $field => $field === 'markup' ? '30' : $northgate]));
        $edit = productRefusal(fn () => app(EditProduct::class)->handle($actor, $id, ['brand' => 'Northgate', $field => $field === 'markup' ? '30' : $northgate]));

        expect($create->field)->toBe($field)
            ->and($create->getMessage())->toContain('is set by an Admin')
            ->and($edit->field)->toBe($field);
    }

    expect(DB::table('audit_entries')->count())->toBe($before)
        ->and(DB::table('products')->count())->toBe(1)
        ->and(app(Products::class)->find($id)?->detail('brand'))->toBeNull();
})->with(['markup', 'active_supplier_id']);

it('shows the markup from the range and the Active Supplier as Admin\'s', function () {
    [, $operations, $range] = productSetUp();
    $product = app(Products::class)->find(draftProduct($operations, $range));

    expect($product?->markupFrom())->toBe('25%, from IP cameras')
        ->and($product?->activeSupplierWords())->toBe('None yet');
});

it('lists Products by SKU with their brand, model, state and Active Supplier', function () {
    [, $operations, $range] = productSetUp();
    draftProduct($operations, $range, ['brand' => 'Northgate', 'model' => 'BL8P']);
    draftProduct($operations, $range, ['sku' => 'cam-0399', 'name' => '2MP analogue dome camera']);

    $rows = app(Products::class)->list();

    expect(array_map(fn ($row) => $row->sku, $rows))->toBe(['cam-0399', 'CAM-0415'])
        ->and($rows[1]->brand)->toBe('Northgate')
        ->and($rows[1]->model)->toBe('BL8P')
        ->and($rows[0]->brand)->toBeNull()
        ->and($rows[0]->statusLabel)->toBe('Draft')
        ->and($rows[0]->saleWords())->toBe('Not on sale')
        ->and($rows[0]->activeSupplierWords())->toBe('None yet');
});

it('refuses Finance every Product write, naming who can, and saves nothing', function () {
    [$admin, $operations, $range] = productSetUp();
    $id = draftProduct($operations, $range);
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    $finance = StaffConsole::active($admin, StaffRole::Finance, 'Bola Finance');
    $before = DB::table('audit_entries')->count();

    foreach ([
        fn () => app(CreateProduct::class)->handle($finance, ['sku' => 'CAM-1', 'name' => 'X', 'product_range_id' => $range]),
        fn () => app(EditProduct::class)->handle($finance, $id, ['brand' => 'X']),
        fn () => app(SetSupplierCost::class)->handle($finance, $id, $northgate, '55'),
    ] as $call) {
        expect($call)->toThrow(CapabilityRefused::class, 'creating and editing Products and their Supplier Costs is for Operations staff and Admins');
    }

    expect(DB::table('audit_entries')->count())->toBe($before);
});

it('answers not found for a Product that does not exist', function () {
    [, $operations] = productSetUp();

    expect(fn () => app(EditProduct::class)->handle($operations, Id::generate(), ['brand' => 'X']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(EditProduct::class)->handle($operations, 'nope', ['brand' => 'X']))->toThrow(ModelNotFoundException::class);
});
