<?php

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\DiscontinueProduct;
use App\Modules\Catalogue\Actions\EditProduct;
use App\Modules\Catalogue\Actions\InvalidProductDetails;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\QuarantineProduct;
use App\Modules\Catalogue\Actions\ReleaseFromQuarantine;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Locks\LockProductRange;
use App\Modules\Catalogue\Locks\LockSupplier;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Queries\ProductGoLive;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockRegistry;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Catalogue\ProductFactory;
use Database\Factories\Catalogue\SupplierFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(fn () => app(Clock::class)->set('2026-11-28T09:00:00Z'));

afterEach(function () {
    app(Clock::class)->reset();
    Product::flushEventListeners();
});

/**
 * @param  Closure(): mixed  $call
 */
function lifecycleRefusal(Closure $call): Throwable
{
    try {
        $call();
    } catch (InvalidProductDetails|TransitionRefused|CapabilityRefused $e) {
        return $e;
    }

    throw new LogicException('The call was not refused.');
}

/**
 * The founder's Admin, an Operations member, an IP cameras range (NCC type
 * approval), Northgate (approved) and Brightwave (not approved).
 *
 * @return array{admin: mixed, operations: mixed, range: string, northgate: string, brightwave: string}
 */
function lifecycleSetUp(): array
{
    $admin = StaffConsole::admin();
    $operations = StaffConsole::active($admin, StaffRole::Operations, 'Chika Operations');
    $range = app(CreateProductRange::class)->handle($admin, 'IP cameras', 'ncc_type_approval')->id;
    $northgate = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
    app(ApproveSupplierWithReason::class)->handle($admin, $northgate, 'Its papers are on their way');
    $brightwave = app(AddSupplier::class)->handle($admin, ['legal_name' => 'Brightwave Wholesale Ltd'])->id;

    return compact('admin', 'operations', 'range', 'northgate', 'brightwave');
}

/** A draft CAM-0415 with every detail answered but those in $missing, and a cost of 55.00 from Northgate. */
function completeDraft(array $s, array $overrides = []): string
{
    $details = [
        ...ProductFactory::COMPLETE,
        'sku' => 'CAM-0415',
        'name' => '8MP PoE bullet camera',
        'model' => 'BL8P',
        'compliance_reference' => 'NCC/TA/2026/0415',
        'product_range_id' => $s['range'],
        ...$overrides,
    ];
    $id = app(CreateProduct::class)->handle($s['operations'], $details)->id;
    app(SetSupplierCost::class)->handle($s['operations'], $id, $s['northgate'], '55.00');

    return $id;
}

/** A complete draft made active, bought from Northgate. */
function activeProduct(array $s, array $overrides = []): string
{
    $id = completeDraft($s, $overrides);
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $s['northgate']);
    app(MakeProductActive::class)->handle($s['operations'], $id);

    return $id;
}

it('declares the lifecycle as a status table: draft, active, discontinued, with quarantine moves only from Active', function () {
    expect(ProductStatus::Draft->lifecycleMoves())->toBe([ProductStatus::ACTIVATE])
        ->and(ProductStatus::Active->lifecycleMoves())->toBe([ProductStatus::QUARANTINE, ProductStatus::RELEASE, ProductStatus::DISCONTINUE])
        ->and(ProductStatus::Discontinued->lifecycleMoves())->toBe([])
        ->and(ProductStatus::Draft->editMove())->toBe('edit')
        ->and(ProductStatus::Active->editMove())->toBe('edit_active')
        ->and(ProductStatus::Discontinued->editMove())->toBeNull()
        ->and(array_map(fn (ProductStatus $s) => $s->label(), ProductStatus::cases()))->toBe(['Draft', 'Active', 'Discontinued']);
});

it('reads "Before it can go live" in words, in order, and counts a draft missing its warranty and Active Supplier as 4 of 6 clear', function () {
    $s = lifecycleSetUp();
    $id = completeDraft($s, ['warranty_months' => null]);

    $product = app(Products::class)->find($id);

    expect(array_map(fn ($line) => $line->label, $product->goLive ?? []))->toBe([
        'A Product Range',
        'A serialised answer',
        'A Warranty Period or None',
        'All four returnability answers',
        'A compliance reference',
        'An Active Supplier with a Supplier Cost above zero',
    ])->and(array_map(fn ($line) => $line->words(), $product->goLive ?? []))->toBe([
        'Clear · IP cameras',
        'Clear · Serialised',
        'Needs action: not given',
        'Clear',
        'Clear · NCC/TA/2026/0415',
        'Needs action: none chosen yet. An Admin chooses it.',
    ])->and($product?->progressWords())->toBe('4 of 6 clear')
        ->and($product?->isReadyToGoLive())->toBeFalse()
        ->and($product?->offBecause())->toBe('Off because 2 lines need action: a Warranty Period or None and an Active Supplier with a Supplier Cost above zero.');
});

it('names each missing returnability answer and the compliance the range needs, and has no compliance line where the range needs none', function () {
    $s = lifecycleSetUp();
    $id = app(CreateProduct::class)->handle($s['operations'], ['sku' => 'CAM-0001', 'name' => 'Camera', 'product_range_id' => $s['range'], 'is_special_order' => 'no', 'is_end_of_life' => 'no'])->id;
    $recorders = app(CreateProductRange::class)->handle($s['admin'], 'Recorders', 'none')->id;
    $other = app(CreateProduct::class)->handle($s['operations'], ['sku' => 'NVR-0001', 'name' => 'NVR', 'product_range_id' => $recorders, 'warranty_none' => true])->id;

    $lines = app(ProductGoLive::class)->for($id) ?? [];
    $byKey = array_column(array_map(fn ($line) => [$line->key, $line->words()], $lines), 1, 0);

    expect($byKey[ProductGoLive::RETURNABILITY])->toBe('Needs action: missing refurbished or demonstration, software or licence')
        ->and($byKey[ProductGoLive::COMPLIANCE])->toBe('Needs action: IP cameras needs its NCC type approval reference')
        ->and(array_map(fn ($line) => $line->key, app(ProductGoLive::class)->for($other) ?? []))->not->toContain(ProductGoLive::COMPLIANCE)
        ->and(app(Products::class)->find($other)?->progressWords())->toBe('2 of 5 clear')
        ->and(app(ProductGoLive::class)->for(Id::generate()))->toBeNull();
});

it('refuses a forced "Make it active" while any line needs action, in words naming the lines, and saves nothing', function () {
    $s = lifecycleSetUp();
    $id = completeDraft($s, ['warranty_months' => null]);
    $before = DB::table('audit_entries')->count();

    $refusal = lifecycleRefusal(fn () => app(MakeProductActive::class)->handle($s['operations'], $id));

    expect($refusal)->toBeInstanceOf(TransitionRefused::class)
        ->and($refusal->getMessage())->toBe('Nothing was changed: 2 lines need action: a Warranty Period or None and an Active Supplier with a Supplier Cost above zero. Complete them first, then make it active.')
        ->and(app(Products::class)->find($id)?->isDraft())->toBeTrue()
        ->and(DB::table('audit_entries')->count())->toBe($before);
});

it('lets an Admin set the first Active Supplier from an approved Supplier with a cost, locking the Supplier then the Product, audited', function () {
    $s = lifecycleSetUp();
    $id = completeDraft($s);
    $held = null;
    Product::updating(function () use (&$held, $id, $s): void {
        $held = [app(LockRegistry::class)->isHeld(LockSupplier::ROOT, $s['northgate']), app(LockRegistry::class)->isHeld(LockProduct::ROOT, $id)];
    });

    expect(app(Products::class)->activeSupplierChoices($id))->toBe([$s['northgate'] => 'Northgate Distribution Ltd · USD 55.00']);

    $product = app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $s['northgate']);

    expect($held)->toBe([true, true])
        ->and($product->activeSupplierWords())->toBe('Northgate Distribution Ltd')
        ->and($product->costFrom($s['northgate'])?->isActive)->toBeTrue()
        ->and($product->isDraft())->toBeTrue()
        ->and($product->needsFirstActiveSupplier())->toBeFalse();

    $audit = app(AuditTrail::class)->forSubject('products', $id);
    $last = $audit[count($audit) - 1];
    expect($last->action)->toBe('catalogue.active_supplier_set')
        ->and($last->actorId)->toBe($s['admin']->id)
        ->and($last->changes['active_supplier_id'])->toEqual(['from' => null, 'to' => $s['northgate']])
        ->and($last->changes['supplier'])->toBe('Northgate Distribution Ltd');

    // Only on a Product that has none: switching it is a later story.
    expect(fn () => app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $s['northgate']))
        ->toThrow(TransitionRefused::class, 'CAM-0415 already has an Active Supplier: Northgate Distribution Ltd.');
});

it('refuses a Supplier that is not approved, or has no cost for the Product, in words beside the Supplier, and saves nothing', function () {
    $s = lifecycleSetUp();
    $id = completeDraft($s);
    app(SetSupplierCost::class)->handle($s['operations'], $id, $s['brightwave'], '50.00');
    $sentinel = app(AddSupplier::class)->handle($s['admin'], [...SupplierFactory::COMPLETE, 'legal_name' => 'Sentinel Imports Nigeria Ltd'])->id;
    app(ApproveSupplierWithReason::class)->handle($s['admin'], $sentinel, 'Its papers are on their way');

    $notApproved = lifecycleRefusal(fn () => app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $s['brightwave']));
    $noCost = lifecycleRefusal(fn () => app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $sentinel));
    $unknown = lifecycleRefusal(fn () => app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, Id::generate()));

    expect($notApproved->errors ?? null)->toBe(['supplier_id' => 'Brightwave Wholesale Ltd is not approved, so it cannot be the Active Supplier. An Admin approves it on its Supplier page first.'])
        ->and($noCost->errors ?? null)->toBe(['supplier_id' => 'Sentinel Imports Nigeria Ltd has no Supplier Cost for CAM-0415. Set one with "Set a cost…" first.'])
        ->and($unknown->errors ?? null)->toBe(['supplier_id' => 'Choose the Supplier to make the Active Supplier.'])
        ->and(app(Products::class)->activeSupplierChoices($id))->toBe([$s['northgate'] => 'Northgate Distribution Ltd · USD 55.00'])
        ->and(app(Products::class)->find($id)?->activeSupplierName)->toBeNull();
});

it('makes a draft with every line clear active, holding the range and the Product, audited with no reason', function () {
    $s = lifecycleSetUp();
    $id = completeDraft($s);
    app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $s['northgate']);
    $held = null;
    Product::updating(function () use (&$held, $id, $s): void {
        $held = [app(LockRegistry::class)->isHeld(LockProductRange::ROOT, $s['range']), app(LockRegistry::class)->isHeld(LockProduct::ROOT, $id)];
    });

    $product = app(MakeProductActive::class)->handle($s['operations'], $id);

    expect($held)->toBe([true, true])
        ->and($product->isActive())->toBeTrue()
        ->and($product->isOnSale())->toBeTrue()
        ->and($product->lifecycleWords())->toBe('Active · On sale');

    $audit = app(AuditTrail::class)->forSubject('products', $id);
    $last = $audit[count($audit) - 1];
    expect($last->action)->toBe('catalogue.product_made_active')
        ->and($last->changes['status'])->toEqual(['from' => 'draft', 'to' => 'active'])
        ->and($last->changes)->not->toHaveKey('reason');

    expect(fn () => app(MakeProductActive::class)->handle($s['operations'], $id))
        ->toThrow(TransitionRefused::class, 'CAM-0415 is Active, so it cannot be made active. Only a draft is. Nothing was changed.');
});

it('discontinues an active Product with a reason, audited, refuses an empty reason beside the field, and lets no move leave Discontinued', function () {
    $s = lifecycleSetUp();
    $id = activeProduct($s);

    $empty = lifecycleRefusal(fn () => app(DiscontinueProduct::class)->handle($s['operations'], $id, '   '));
    expect($empty->errors ?? null)->toBe(['reason' => DiscontinueProduct::REASON_NEEDED])
        ->and(app(Products::class)->find($id)?->isActive())->toBeTrue();

    $product = app(DiscontinueProduct::class)->handle($s['operations'], $id, ' The maker stopped it. ');

    expect($product->isDiscontinued())->toBeTrue()
        ->and($product->lifecycleWords())->toBe('Discontinued · Not on sale');

    $audit = app(AuditTrail::class)->forSubject('products', $id);
    $last = $audit[count($audit) - 1];
    expect($last->action)->toBe('catalogue.product_discontinued')
        ->and($last->changes['status'])->toEqual(['from' => 'active', 'to' => 'discontinued'])
        ->and($last->changes['reason'])->toBe('The maker stopped it.');

    expect(lifecycleRefusal(fn () => app(MakeProductActive::class)->handle($s['operations'], $id))->getMessage())->toContain('is Discontinued, so it cannot be made active')
        ->and(lifecycleRefusal(fn () => app(QuarantineProduct::class)->handle($s['operations'], $id, 'Why'))->getMessage())->toContain('is Discontinued, so it cannot be quarantined')
        ->and(lifecycleRefusal(fn () => app(DiscontinueProduct::class)->handle($s['operations'], $id, 'Again'))->getMessage())->toContain('is Discontinued, so it cannot be discontinued')
        ->and(lifecycleRefusal(fn () => app(EditProduct::class)->handle($s['operations'], $id, ['brand' => 'X'], 'A reason'))->getMessage())->toContain('is discontinued, so it takes no changes')
        ->and(lifecycleRefusal(fn () => app(SetSupplierCost::class)->handle($s['operations'], $id, $s['northgate'], '60', 'A reason'))->getMessage())->toContain('is discontinued, so it takes no changes')
        ->and(fn () => DB::transaction(fn () => DB::table('products')->where('id', $id)->update(['status' => 'draft', 'active_supplier_id' => null])))->not->toThrow(Throwable::class);
});

it('refuses to discontinue or quarantine a draft, in words', function () {
    $s = lifecycleSetUp();
    $id = completeDraft($s);

    expect(lifecycleRefusal(fn () => app(DiscontinueProduct::class)->handle($s['operations'], $id, 'Why'))->getMessage())->toBe('CAM-0415 is Draft, so it cannot be discontinued. Only an active Product is. Nothing was changed.')
        ->and(lifecycleRefusal(fn () => app(QuarantineProduct::class)->handle($s['operations'], $id, 'Why'))->getMessage())->toBe('CAM-0415 is Draft, so it cannot be quarantined. Only an active Product is. Nothing was changed.')
        ->and(lifecycleRefusal(fn () => app(ReleaseFromQuarantine::class)->handle($s['operations'], $id, 'Why'))->getMessage())->toBe('CAM-0415 is Draft, so it has no quarantine to clear. Nothing was changed.');
});

it('sets the quarantine flag on an active Product with a reason and clears it with one, both audited', function () {
    $s = lifecycleSetUp();
    $id = activeProduct($s);

    expect(lifecycleRefusal(fn () => app(QuarantineProduct::class)->handle($s['operations'], $id, ''))->errors ?? null)->toBe(['reason' => QuarantineProduct::REASON_NEEDED])
        ->and(lifecycleRefusal(fn () => app(ReleaseFromQuarantine::class)->handle($s['operations'], $id, 'Why'))->getMessage())->toBe('CAM-0415 is not quarantined. Nothing was changed.');

    $on = app(QuarantineProduct::class)->handle($s['operations'], $id, 'Failed its power-on test');

    expect($on->quarantined)->toBeTrue()
        ->and($on->quarantineReason)->toBe('Failed its power-on test')
        ->and($on->isActive())->toBeTrue()
        ->and($on->isOnSale())->toBeFalse()
        ->and($on->lifecycleWords())->toBe('Active · Quarantined, not on sale')
        ->and(lifecycleRefusal(fn () => app(QuarantineProduct::class)->handle($s['operations'], $id, 'Again'))->getMessage())->toBe('CAM-0415 is already quarantined. Nothing was changed.')
        ->and(lifecycleRefusal(fn () => app(ReleaseFromQuarantine::class)->handle($s['operations'], $id, ''))->errors ?? null)->toBe(['reason' => ReleaseFromQuarantine::REASON_NEEDED]);

    $off = app(ReleaseFromQuarantine::class)->handle($s['operations'], $id, 'The Supplier replaced the batch');

    expect($off->quarantined)->toBeFalse()
        ->and($off->quarantineReason)->toBeNull()
        ->and($off->isOnSale())->toBeTrue();

    $audit = app(AuditTrail::class)->forSubject('products', $id);
    $actions = array_map(fn ($entry) => $entry->action, $audit);
    $set = $audit[count($audit) - 2];
    $cleared = $audit[count($audit) - 1];

    expect(array_slice($actions, -2))->toBe(['catalogue.product_quarantined', 'catalogue.product_released_from_quarantine'])
        ->and($set->changes['quarantined'])->toEqual(['from' => false, 'to' => true])
        ->and($set->changes['reason'])->toBe('Failed its power-on test')
        ->and($set->changes)->not->toHaveKey('quarantine_reason')
        ->and($cleared->changes['quarantined'])->toEqual(['from' => true, 'to' => false])
        ->and($cleared->changes['reason'])->toBe('The Supplier replaced the batch')
        ->and($cleared->changes)->not->toHaveKey('quarantine_reason');
});

it('takes a quarantined Product out of quarantine as it is discontinued', function () {
    $s = lifecycleSetUp();
    $id = activeProduct($s);
    app(QuarantineProduct::class)->handle($s['operations'], $id, 'Held');

    $product = app(DiscontinueProduct::class)->handle($s['operations'], $id, 'Withdrawn');

    expect($product->isDiscontinued())->toBeTrue()->and($product->quarantined)->toBeFalse();
});

it('keeps the lifecycle rules in the database too: three states, quarantine only when active and with its reason, and what going live needs', function (bool $active, array $row, string $constraint) {
    $s = lifecycleSetUp();
    $id = $active ? activeProduct($s) : completeDraft($s);

    expect(fn () => DB::transaction(fn () => DB::table('products')->where('id', $id)->update($row)))->toThrow(QueryException::class, $constraint);
})->with([
    'an unknown state' => [true, ['status' => 'paused'], 'products_status_check'],
    'a quarantined draft' => [false, ['quarantined' => true, 'quarantine_reason' => 'Held'], 'products_quarantine_check'],
    'a quarantine without a reason' => [true, ['quarantined' => true], 'products_quarantine_check'],
    'active with no Active Supplier' => [false, ['status' => 'active'], 'products_live_check'],
    'active with no warranty' => [true, ['warranty_months' => null, 'warranty_none' => false], 'products_live_check'],
]);

it('refuses an edit to an active Product without a reason, and saves one with its reason in the audit row', function () {
    $s = lifecycleSetUp();
    $id = activeProduct($s);

    expect(lifecycleRefusal(fn () => app(EditProduct::class)->handle($s['operations'], $id, ['brand' => 'Northgate Vision']))->errors ?? null)
        ->toBe(['reason' => EditProduct::REASON_NEEDED]);

    $product = app(EditProduct::class)->handle($s['operations'], $id, ['brand' => 'Northgate Vision'], 'The maker renamed its camera line');

    expect($product->detail('brand'))->toBe('Northgate Vision')->and($product->isActive())->toBeTrue();

    $audit = app(AuditTrail::class)->forSubject('products', $id);
    $last = $audit[count($audit) - 1];
    expect($last->action)->toBe('catalogue.product_edited')
        ->and($last->changes['brand'])->toEqual(['from' => 'Northgate', 'to' => 'Northgate Vision'])
        ->and($last->changes['reason'])->toBe('The maker renamed its camera line');

    // An unchanged save is still nothing changed, reason or not.
    expect(lifecycleRefusal(fn () => app(EditProduct::class)->handle($s['operations'], $id, ['brand' => 'Northgate Vision']))->field ?? null)->toBe(InvalidProductDetails::NOTHING);
});

it('refuses clearing a detail an active Product needs, naming the line', function (array $details, string $field, string $words) {
    $s = lifecycleSetUp();
    $id = activeProduct($s);

    expect(lifecycleRefusal(fn () => app(EditProduct::class)->handle($s['operations'], $id, $details, 'Tidying up'))->errors[$field] ?? null)->toBe($words)
        ->and(app(Products::class)->find($id)?->isReadyToGoLive())->toBeTrue();
})->with([
    'the Warranty Period' => [['warranty_months' => null], 'warranty_months', 'An active Product needs its Warranty Period.'],
    'the serialised answer' => [['is_serialised' => null], 'is_serialised', 'An active Product needs its serialised answer.'],
    'a returnability answer' => [['is_end_of_life' => ''], 'is_end_of_life', 'An active Product needs all four returnability answers.'],
    'the compliance reference' => [['compliance_reference' => ''], 'compliance_reference', 'An active Product needs its compliance reference.'],
]);

it('lets an unrelated edit through when a line already needed action before it, but still holds the lines that were clear', function () {
    $s = lifecycleSetUp();
    $none = app(CreateProductRange::class)->handle($s['admin'], 'Recorders', 'none')->id;
    $id = activeProduct($s, ['product_range_id' => $none, 'compliance_reference' => null]);
    // The range comes to need a compliance reference after go-live.
    DB::table('product_ranges')->where('id', $none)->update(['compliance' => 'ncc_type_approval']);

    $product = app(EditProduct::class)->handle($s['operations'], $id, ['brand' => 'Northgate Vision'], 'The maker renamed its camera line');

    expect($product->detail('brand'))->toBe('Northgate Vision')
        ->and(lifecycleRefusal(fn () => app(EditProduct::class)->handle($s['operations'], $id, ['warranty_months' => null], 'Tidying up'))->errors ?? null)
        ->toBe(['warranty_months' => 'An active Product needs its Warranty Period.']);
});

it('lets an active Product swap months for None, since the warranty line stays clear', function () {
    $s = lifecycleSetUp();
    $id = activeProduct($s);

    $product = app(EditProduct::class)->handle($s['operations'], $id, ['warranty_months' => null, 'warranty_none' => true], 'Sold without warranty from now on');

    expect($product->detail('warranty_none'))->toBeTrue()->and($product->isReadyToGoLive())->toBeTrue();
});

it('finds a Product by a near SKU first, by a one-letter typo in its name, and nothing for no match', function () {
    $s = lifecycleSetUp();
    completeDraft($s);
    app(CreateProduct::class)->handle($s['operations'], ['sku' => 'CAM-0412', 'name' => '4MP PoE dome camera', 'brand' => 'Sentinel', 'model' => 'DM4P', 'product_range_id' => $s['range']]);
    app(CreateProduct::class)->handle($s['operations'], ['sku' => 'NVR-0208', 'name' => '8-channel PoE NVR', 'brand' => 'Northgate', 'model' => 'NV8P2', 'product_range_id' => $s['range']]);
    $skus = fn (string $search, string $chip = Products::ALL): array => array_map(fn ($row) => $row->sku, app(Products::class)->list($chip, $search));

    expect($skus('CAM-0145')[0] ?? null)->toBe('CAM-0415')
        ->and($skus('cam-0412')[0] ?? null)->toBe('CAM-0412')
        ->and($skus('dm4p'))->toBe(['CAM-0412'])
        ->and($skus('NV8P3')[0] ?? null)->toBe('NVR-0208')
        ->and($skus('bulet'))->toBe(['CAM-0415'])
        ->and($skus('Sentinal'))->toBe(['CAM-0412'])
        ->and($skus('  '))->toBe(['CAM-0412', 'CAM-0415', 'NVR-0208'])
        ->and($skus('router'))->toBe([])
        ->and($skus('100%_'))->toBe([])
        ->and($skus('CAM', Products::DISCONTINUED))->toBe([]);
});

it('uses pg_trgm with a trigram index on the SKU, name, brand and model', function () {
    $indexes = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'products' AND indexdef LIKE '%gin_trgm_ops%'"))
        ->pluck('indexname')->sort()->values()->all();

    expect($indexes)->toBe(['products_brand_trgm', 'products_model_trgm', 'products_name_trgm', 'products_sku_trgm'])
        ->and(DB::scalar("SELECT count(*) FROM pg_extension WHERE extname = 'pg_trgm'"))->toBe(1);
});

it('counts the chips: All, Needs attention (quarantined only), Drafts and Discontinued, and shows a draft\'s progress', function () {
    $s = lifecycleSetUp();
    $quarantined = activeProduct($s);
    app(QuarantineProduct::class)->handle($s['operations'], $quarantined, 'Held');
    $discontinued = activeProduct($s, ['sku' => 'CAM-0399', 'model' => 'BL2A']);
    app(DiscontinueProduct::class)->handle($s['operations'], $discontinued, 'Gone');
    app(CreateProduct::class)->handle($s['operations'], ['sku' => 'CAM-0001', 'name' => 'A draft', 'product_range_id' => $s['range']]);

    $rows = app(Products::class)->list(Products::DRAFTS);

    expect(app(Products::class)->chipCounts())->toBe([Products::ALL => 3, Products::NEEDS_ATTENTION => 1, Products::DRAFTS => 1, Products::DISCONTINUED => 1])
        ->and(array_map(fn ($row) => $row->sku, app(Products::class)->list(Products::NEEDS_ATTENTION)))->toBe(['CAM-0415'])
        ->and(array_map(fn ($row) => $row->sku, $rows))->toBe(['CAM-0001'])
        ->and($rows[0]->progress)->toBe('1 of 6 clear')
        ->and($rows[0]->saleWords())->toBe('Not on sale')
        ->and(app(Products::class)->list(Products::NEEDS_ATTENTION)[0]->saleWords())->toBe('Quarantined, not on sale')
        ->and(app(Products::class)->list(Products::NEEDS_ATTENTION)[0]->progress)->toBeNull()
        ->and(app(Products::class)->list(Products::NEEDS_ATTENTION)[0]->activeSupplierWords())->toBe('Northgate Distribution Ltd')
        ->and(fn () => app(Products::class)->list('nope'))->toThrow(LogicException::class);
});

it('refuses every out-of-role lifecycle Action, naming who can, and saves nothing', function () {
    $s = lifecycleSetUp();
    $draft = completeDraft($s);
    $active = activeProduct($s, ['sku' => 'CAM-0399', 'model' => 'BL2A']);
    $finance = StaffConsole::active($s['admin'], StaffRole::Finance, 'Bola Finance');
    $before = DB::table('audit_entries')->count();

    foreach ([
        fn () => app(MakeProductActive::class)->handle($finance, $draft),
        fn () => app(DiscontinueProduct::class)->handle($finance, $active, 'Why'),
        fn () => app(QuarantineProduct::class)->handle($finance, $active, 'Why'),
        fn () => app(ReleaseFromQuarantine::class)->handle($finance, $active, 'Why'),
    ] as $call) {
        expect($call)->toThrow(CapabilityRefused::class, 'making Products active, discontinuing and quarantining them is for Operations staff and Admins');
    }

    foreach ([$s['operations'], $finance] as $actor) {
        expect(fn () => app(SetFirstActiveSupplier::class)->handle($actor, $draft, $s['northgate']))
            ->toThrow(CapabilityRefused::class, 'setting a Product\'s first Active Supplier is for Admins');
    }

    expect(DB::table('audit_entries')->count())->toBe($before)
        ->and(app(Products::class)->find($draft)?->activeSupplierName)->toBeNull();
});

it('answers not found for a Product that does not exist', function (string $id) {
    $s = lifecycleSetUp();

    expect(fn () => app(MakeProductActive::class)->handle($s['operations'], $id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(QuarantineProduct::class)->handle($s['operations'], $id, 'Why'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(SetFirstActiveSupplier::class)->handle($s['admin'], $id, $s['northgate']))->toThrow(ModelNotFoundException::class);
})->with(['an unknown id' => Id::generate(), 'not an id' => 'nope']);
