<?php

use App\Console\Commands\SeedTestState;
use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Fakes\FakeFileScanner;
use App\Modules\Catalogue\Queries\ProductRanges;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Catalogue\Queries\SupplierPapers;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Approvals\VatRateChange;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use App\Modules\Staff\Queries\PendingApprovals;
use App\Modules\Staff\StatusTables\StaffAccountStatus;
use Database\Factories\ActionFactory;
use Database\Factories\Catalogue\ProductRangesScenario;
use Database\Factories\Catalogue\ProductsScenario;
use Database\Factories\Catalogue\SuppliersScenario;
use Database\Factories\Staff\ActiveFinanceScenario;
use Database\Factories\Staff\ActiveOperationsScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeS3;

uses(RefreshDatabase::class);

it('registers the seeding command in testing', function () {
    expect(Artisan::all())->toHaveKey('app:seed-test-state');

    $this->artisan('app:seed-test-state')->assertSuccessful();
});

it('refuses an unknown scenario', function () {
    $this->artisan('app:seed-test-state', ['scenarios' => ['no-such-scenario']])->assertFailed();
});

it('does not register the seeding command in production', function () {
    $result = Process::path(base_path())->timeout(180)
        ->env(['APP_ENV' => 'production'])
        ->run([PHP_BINARY, 'artisan', 'app:seed-test-state', '--no-interaction']);

    expect($result->failed())->toBeTrue()
        ->and($result->output().$result->errorOutput())->toMatch('/no commands defined in the "app" namespace|"app:seed-test-state" is not defined/');

    $list = Process::path(base_path())->timeout(180)->env(['APP_ENV' => 'production'])->run([PHP_BINARY, 'artisan', 'list', '--raw']);

    expect($list->successful())->toBeTrue()
        ->and($list->output())->not->toContain('app:seed-test-state');
});

it('is enabled only in local and testing', function (string $environment, bool $enabled) {
    app()->detectEnvironment(fn () => $environment);

    $command = new SeedTestState;
    $command->setLaravel(app());

    expect($command->isEnabled())->toBe($enabled);
})->with([
    ['local', true],
    ['testing', true],
    ['staging', false],
    ['production', false],
]);

it('refuses to build factories outside local and testing', function () {
    app()->detectEnvironment(fn () => 'production');

    ActionFactory::assertAvailable();
})->throws(LogicException::class, 'Test factories exist only in local and testing');

it('seeds the accessibility run\'s state: the founder, an invitee and an active Operations member with Support duties Off', function () {
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'invited-staff', 'active-operations']])->assertSuccessful();

    $operations = StaffMember::query()->where('email', ActiveOperationsScenario::EMAIL)->firstOrFail();

    expect(StaffMember::query()->count())->toBe(3)
        ->and($operations->name)->toBe(ActiveOperationsScenario::NAME)
        ->and($operations->role)->toBe(StaffRole::Operations)
        ->and($operations->status)->toBe(StaffAccountStatus::Active)
        ->and($operations->support_duties)->toBeFalse()
        ->and($operations->getAppAuthenticationSecret())->toBe(ActiveOperationsScenario::SECRET)
        ->and(Hash::check(ActiveOperationsScenario::PASSWORD, (string) $operations->password))->toBeTrue();
});

it('seeds an active Finance member and two Product Ranges at the starting markup, through Actions', function () {
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'active-finance', 'product-ranges']])->assertSuccessful();

    $finance = StaffMember::query()->where('email', ActiveFinanceScenario::EMAIL)->firstOrFail();
    $ranges = app(ProductRanges::class)->all();
    $markups = app(PricingRules::class)->markups();

    expect($finance->role)->toBe(StaffRole::Finance)
        ->and($finance->status)->toBe(StaffAccountStatus::Active)
        ->and(array_map(fn ($range) => $range->name, $ranges))->toBe(array_keys(ProductRangesScenario::RANGES))
        ->and(array_map(fn ($markup) => $markup->words(), array_values($markups)))->toBe(['25%', '25%']);

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['product-ranges']])->assertSuccessful();
    expect(app(ProductRanges::class)->all())->toHaveCount(2);
});

it('seeds three Suppliers through Actions: approved, approved with a reason, and not approved with gaps', function () {
    $s3 = FakeS3::install();
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'suppliers']])->assertSuccessful();

    $byName = [];

    foreach (app(Suppliers::class)->list() as $supplier) {
        $byName[$supplier->legalName] = $supplier;
    }

    expect(array_keys($byName))->toBe([SuppliersScenario::WITH_GAPS, SuppliersScenario::APPROVED, SuppliersScenario::APPROVED_WITH_REASON])
        ->and($byName[SuppliersScenario::APPROVED]->isApproved)->toBeTrue()
        ->and($byName[SuppliersScenario::APPROVED]->progressWords())->toBe('9 of 9 clear')
        ->and($byName[SuppliersScenario::APPROVED]->approvedWithReason())->toBeFalse()
        ->and(array_map(fn ($paper) => "{$paper->label} {$paper->version}", app(SupplierPapers::class)->onFile($byName[SuppliersScenario::APPROVED]->id)))->toBe([
            'Signed supplier agreement 2', 'Signed supplier agreement 1', 'CAC certificate 1', 'TIN certificate 1', 'Authorised-distributor letter: Northgate 1',
        ])
        ->and($s3->keys('evidence/'))->toHaveCount(5)
        ->and($s3->keys('quarantine/'))->toBe([])
        ->and($byName[SuppliersScenario::APPROVED_WITH_REASON]->approvalReason)->toBe(SuppliersScenario::REASON)
        ->and($byName[SuppliersScenario::WITH_GAPS]->isApproved)->toBeFalse()
        ->and(app(Suppliers::class)->doaWindowDays($byName[SuppliersScenario::WITH_GAPS]->id))->toBe(14);

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['suppliers']])->assertSuccessful();
    expect(app(Suppliers::class)->list())->toHaveCount(3);
});

it('approves the Supplier with an honest reason where storage is missing or does not answer', function (bool $configured) {
    if ($configured) {
        FakeS3::install()->down = ['CreateMultipartUpload'];
    }

    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'suppliers']])->assertSuccessful();
    $approved = array_values(array_filter(app(Suppliers::class)->list(), fn ($supplier) => $supplier->legalName === SuppliersScenario::APPROVED))[0];

    expect($approved->approvalReason)->toBe(SuppliersScenario::NO_STORAGE_REASON);
})->with([false, true]);

it('seeds four Products through Actions: a draft with gaps, an active one, a quarantined one and a discontinued one', function () {
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'product-ranges', 'suppliers', 'products']])->assertSuccessful();

    $bySku = [];

    foreach (app(Products::class)->list() as $row) {
        $bySku[$row->sku] = app(Products::class)->find($row->id);
    }

    expect(array_keys($bySku))->toBe([ProductsScenario::WITH_GAPS, ProductsScenario::DISCONTINUED, ProductsScenario::COMPLETE, ProductsScenario::QUARANTINED])
        ->and($bySku[ProductsScenario::WITH_GAPS]?->detail('is_serialised'))->toBeNull()
        ->and($bySku[ProductsScenario::WITH_GAPS]?->complianceNeeded)->toBeTrue()
        ->and($bySku[ProductsScenario::WITH_GAPS]?->costs)->toBe([])
        ->and($bySku[ProductsScenario::WITH_GAPS]?->isDraft())->toBeTrue()
        ->and($bySku[ProductsScenario::WITH_GAPS]?->progressWords())->toBe('1 of 6 clear')
        ->and($bySku[ProductsScenario::COMPLETE]?->rangeName)->toBe('Recorders')
        ->and($bySku[ProductsScenario::COMPLETE]?->lifecycleWords())->toBe('Active · On sale')
        ->and($bySku[ProductsScenario::COMPLETE]?->activeSupplierWords())->toBe(SuppliersScenario::APPROVED)
        ->and(array_map(fn ($cost) => $cost->words(), $bySku[ProductsScenario::COMPLETE]->costs ?? []))->toBe(['USD 96.50', 'USD 99.00'])
        ->and($bySku[ProductsScenario::QUARANTINED]?->quarantineReason)->toBe(ProductsScenario::QUARANTINE_REASON)
        ->and($bySku[ProductsScenario::DISCONTINUED]?->isDiscontinued())->toBeTrue();

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['products']])->assertSuccessful();
    expect(app(Products::class)->list())->toHaveCount(4);
});

it('seeds a Platform Rate with a short history through Actions, still to be reconfirmed today', function () {
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'active-finance', 'platform-rate']])->assertSuccessful();
    $rate = app(PlatformRates::class)->inForce();

    expect(app(Clock::class)->now()->toIso8601ZuluString())->toBe('2026-12-26T09:00:00Z')
        ->and($rate?->words())->toBe('₦1,368.00 to the dollar')
        ->and($rate?->isConfirmedToday)->toBeFalse()
        ->and(array_map(fn ($line) => "{$line->when} {$line->who} {$line->what}", app(PlatformRates::class)->history(10)))->toBe([
            'Fri 25 Dec, 10:00 am Dayo F. Reconfirmed', 'Thu 24 Dec, 10:00 am Dayo F. Changed', 'Wed 23 Dec, 10:00 am Dayo F. First rate',
        ]);

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['platform-rate']])->assertSuccessful();
    expect(app(PlatformRates::class)->historyCount())->toBe(3);
    app(Clock::class)->reset();
});

it('seeds a rate change waiting for a second person, asked by Finance', function () {
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    $waiting = fn () => app(PendingApprovals::class)->waitingAbout(PlatformRateChange::KIND, app(PlatformRates::class)->id());
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'active-finance', 'platform-rate', 'rate-request']])->assertSuccessful();
    $request = $waiting();

    expect($request?->requestedByName)->toBe('Dayo F.')
        ->and(app(PlatformRateChange::class)->describe((string) $request?->changeId)->title)->toBe('Platform Rate: ₦1,368.00 to ₦1,414.50')
        ->and(app(PlatformRates::class)->inForce()?->words())->toBe('₦1,368.00 to the dollar');

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['rate-request']])->assertSuccessful();
    expect($waiting()?->id)->toBe($request?->id);
    app(Clock::class)->reset();
});

it('seeds a VAT rate change waiting for a second person, asked by the Admin', function () {
    $waiting = fn () => app(PendingApprovals::class)->waitingAbout(VatRateChange::KIND, app(PricingRules::class)->vatRate()->id);
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'vat-request']])->assertSuccessful();
    $request = $waiting();

    expect($request?->requestedByName)->toBe('Ada F.')
        ->and(app(VatRateChange::class)->describe((string) $request?->changeId)->title)->toBe('VAT rate: 7.5% to 10%')
        ->and(app(PricingRules::class)->vatRate()->words())->toBe('7.5%');

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['vat-request']])->assertSuccessful();
    expect($waiting()?->id)->toBe($request?->id);
});

it('seeds bank details in force for one Supplier and waiting for Finance for another', function () {
    FakeS3::install();
    $words = function (): array {
        $all = [];

        foreach (app(Suppliers::class)->list() as $supplier) {
            $all[$supplier->legalName] = app(SupplierBankAccounts::class)->standing($supplier->id)->words();
        }

        return $all;
    };
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'active-finance', 'suppliers', 'supplier-bank-details']])->assertSuccessful();

    expect($words())->toBe([
        SuppliersScenario::WITH_GAPS => 'Bank details waiting for Finance',
        SuppliersScenario::APPROVED => 'Bank details on file',
        SuppliersScenario::APPROVED_WITH_REASON => 'No bank details on file',
    ]);

    // Seeding again adds nothing.
    $this->artisan('app:seed-test-state', ['scenarios' => ['supplier-bank-details']])->assertSuccessful();
    expect($words())->toHaveCount(3);
});

it('seeds the Suppliers without a bank-details key, saying why the checklist was not met', function () {
    FakeS3::install();
    config(['services.supplier_bank_details.key' => null]);
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'suppliers', 'supplier-bank-details']])->assertSuccessful();
    $approved = array_values(array_filter(app(Suppliers::class)->list(), fn ($supplier) => $supplier->legalName === SuppliersScenario::APPROVED))[0];

    expect($approved->approvalReason)->toBe(SuppliersScenario::NO_KEY_REASON);
});

it('approves the Supplier with an honest reason where its papers are uploaded but refused', function () {
    FakeS3::install();
    $scanner = app(FileScanner::class);
    assert($scanner instanceof FakeFileScanner);
    $scanner->findInNext(5);
    $this->artisan('app:seed-test-state', ['scenarios' => ['first-admin', 'suppliers']])->assertSuccessful();
    $approved = array_values(array_filter(app(Suppliers::class)->list(), fn ($supplier) => $supplier->legalName === SuppliersScenario::APPROVED))[0];

    expect($approved->approvalReason)->toBe(SuppliersScenario::PAPERS_REFUSED_REASON);
});
