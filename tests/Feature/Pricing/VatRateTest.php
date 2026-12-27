<?php

use App\Modules\Catalogue\Queries\Products;
use App\Modules\Pricing\Actions\ApproveVatRateChange;
use App\Modules\Pricing\Actions\InvalidVatDetails;
use App\Modules\Pricing\Actions\RequestPlatformRateChange;
use App\Modules\Pricing\Actions\RequestVatRateChange;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Actions\VatChangeRefused;
use App\Modules\Pricing\Filament\PricingAndRules;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Filament\AuditWords;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Filament\Pages\Approvals;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\OnSale;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    // 10:00 am on Sunday 27 December in Lagos.
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    StaffConsole::useConsole();
    $this->admin = StaffConsole::admin();
    $this->second = StaffConsole::active($this->admin, StaffRole::Admin, 'Tolu Kay');
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    $this->operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Obi');
});

afterEach(fn () => app(Clock::class)->reset());

function askVat(StaffMember $actor, string $vat = '10', string $reason = 'The Finance Act'): Approval
{
    return app(RequestVatRateChange::class)->handle($actor, $vat, $reason);
}

function vatNow(): string
{
    return app(PricingRules::class)->vatRate()->words();
}

/** Runs $act, which must be refused with $refusal and write nothing, and returns the refusal. */
function vatRefusal(string $refusal, Closure $act): Throwable
{
    $rows = fn (): array => array_map(fn (string $table): string => (string) json_encode(DB::table($table)->orderBy('id')->get()), ['pending_approvals', 'vat_rate_requests', 'pricing_settings', 'audit_entries']);
    $before = $rows();

    try {
        $act();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($refusal)->and($rows())->toBe($before);

        return $e;
    }

    throw new LogicException('It was not refused.');
}

it('starts at 7.5%', fn () => expect(vatNow())->toBe('7.5%'));

it('asks without changing the VAT rate, for 7 days, audited', function () {
    $request = askVat($this->admin, ' 10% ', " The Finance Act\u{A0}");
    $entry = app(AuditTrail::class)->latestFor('pending_approvals', $request->id);

    expect(vatNow())->toBe('7.5%')
        ->and($request->isWaiting())->toBeTrue()
        ->and($request->expiresAt->toIso8601ZuluString())->toBe('2027-01-03T09:00:00Z')
        ->and((array) DB::table('vat_rate_requests')->first(['against_percent', 'percent']))->toBe(['against_percent' => '7.5000', 'percent' => '10.0000'])
        ->and($entry?->action)->toBe('approvals.change_requested')
        ->and($entry?->changes)->toMatchArray(['change' => 'VAT rate: 7.5% to 10%', 'reason' => 'The Finance Act']);
});

it('refuses a bad VAT rate beside its field, and keeps nothing', function (string $vat, string $words) {
    $e = vatRefusal(InvalidVatDetails::class, fn () => askVat($this->admin, $vat));

    expect($e instanceof InvalidVatDetails ? $e->errors : [])->toBe(['vat' => $words]);
})->with([
    ['-1', 'The VAT rate cannot be below zero.'],
    ['-0.0001', 'The VAT rate cannot be below zero.'],
    ['100.01', 'The VAT rate cannot be above 100%.'],
    ['100.00001', 'The VAT rate cannot be above 100%.'],
    ['1000', 'The VAT rate cannot be above 100%.'],
    ['ten', 'Enter a percentage, like 25 or 27.5.'],
    ['', 'Enter a percentage, like 25 or 27.5.'],
    ['7.12345', 'Use at most four decimal places, like 27.1234.'],
    ['7.50', 'The VAT rate is already 7.5%. Enter a new rate, or cancel.'],
]);

it('refuses no reason, and says every refusal at once', function () {
    $e = vatRefusal(InvalidVatDetails::class, fn () => askVat($this->admin, '101', " \u{A0} "));

    expect($e instanceof InvalidVatDetails ? array_keys($e->errors) : [])->toBe(['vat', 'reason']);
});

it('takes 0, 100 and four decimal places', function (string $vat, string $words) {
    app(ApproveVatRateChange::class)->handle($this->finance, askVat($this->admin, $vat)->id);
    expect(vatNow())->toBe($words);
})->with([['0', '0%'], ['100', '100%'], ['100.0000', '100%'], ['7.1234', '7.1234%']]);

it('refuses a second request, naming who asked and when', function () {
    askVat($this->admin);

    expect(vatRefusal(VatChangeRefused::class, fn () => askVat($this->second, '12'))->getMessage())
        ->toBe('Nothing was asked: Ada F. already asked for a change of the VAT rate at 10:00 am, and it still waits. Only one waits at a time.');
});

it('is in force only when a Finance member or another Admin approves, audited naming both, and prices follow', function (bool $byFinance) {
    app(SetPlatformRate::class)->handle($this->admin, '1,330', 'Our bank', '0', 'The first rate', true);
    $product = OnSale::product($this->admin, 'NVR-0001', '100');
    $selling = fn (): ?string => app(Products::class)->find($product)?->price?->sellingWords();
    $approver = $byFinance ? $this->finance : $this->second;
    $request = askVat($this->admin);
    expect($selling())->toBe('₦178,718.75, VAT included');

    $rate = app(ApproveVatRateChange::class)->handle($approver, $request->id, 'Checked the Act');
    $entry = app(AuditTrail::class)->latestFor(...$rate->auditSubject());

    expect($rate->words())->toBe('10%')
        ->and($selling())->toBe('₦182,875.00, VAT included')
        ->and([$entry?->action, $entry?->actorId])->toBe(['pricing.vat_rate_approved', $approver->id])
        ->and($entry?->changes)->toEqual(['vat_percent' => ['from' => '7.5', 'to' => '10'], 'asked_by' => $this->admin->id, 'reason' => 'The Finance Act'])
        ->and(app(AuditWords::class)->what($entry))->toBe('VAT rate approved')
        ->and(app(AuditWords::class)->changes($entry, app(AuditWords::class)->staffNames([$entry])))->toBe(['Reason: The Finance Act', 'Asked by: Ada Founder', 'VAT percent: from 7.5 to 10']);
})->with([true, false]);

it('refuses the requester and Operations, naming who can, and Finance to ask', function () {
    $request = askVat($this->admin);

    expect(vatRefusal(TransitionRefused::class, fn () => app(ApproveVatRateChange::class)->handle($this->admin, $request->id))->getMessage())
        ->toBe('Nothing was changed: you asked for this, so somebody else must decide it.')
        ->and(vatRefusal(CapabilityRefused::class, fn () => app(ApproveVatRateChange::class)->handle($this->operations, $request->id))->getMessage())
        ->toContain('approving or declining a VAT rate change is for Finance staff and Admins.')
        ->and(vatRefusal(CapabilityRefused::class, fn () => askVat($this->finance))->getMessage())
        ->toContain('asking for a VAT rate change is for Admins.')
        ->and(vatRefusal(CapabilityRefused::class, fn () => askVat($this->operations))->getMessage())->toContain('is for Admins.');
});

it('changes nothing when it is declined, withdrawn or lapses, and can then be asked again', function (string $end) {
    $request = askVat($this->admin);
    match ($end) {
        'declined' => app(DeclineApproval::class)->handle($this->finance, $request->id, 'Not yet law'),
        'withdrawn' => app(WithdrawApproval::class)->handle($this->admin, $request->id),
        default => app(Clock::class)->set('2027-01-03T09:00:00Z'),
    };

    expect(app(PendingApprovals::class)->find($request->id)?->status->value)->toBe($end);
    vatRefusal(TransitionRefused::class, fn () => app(ApproveVatRateChange::class)->handle($this->second, $request->id));
    expect(vatNow())->toBe('7.5%')->and(askVat($this->second)->isWaiting())->toBeTrue();
})->with(['declined', 'withdrawn', 'lapsed']);

it('can be approved until the second before it lapses', function () {
    $request = askVat($this->admin);
    app(Clock::class)->set('2027-01-03T08:59:59Z');
    app(ApproveVatRateChange::class)->handle($this->finance, $request->id);

    expect(vatNow())->toBe('10%');
});

it('refuses to approve against another VAT rate than the one asked about', function () {
    $request = askVat($this->admin);
    // No Action leaves this state.
    DB::table('pricing_settings')->where('key', 'vat_rate')->update(['percent' => '8']);

    expect(vatRefusal(ChangeNoLongerApplies::class, fn () => app(ApproveVatRateChange::class)->handle($this->finance, $request->id))->getMessage())
        ->toContain('the VAT rate is no longer the one this was asked against')
        ->and(app(PendingApprovals::class)->find($request->id)?->isWaiting())->toBeTrue();
});

it('is held in the database: from 0 to 100, and what was asked is never edited', function (string $statement, string $words) {
    askVat($this->admin);

    expect(fn () => DB::transaction(fn () => DB::statement($statement)))->toThrow(QueryException::class, $words);
})->with([
    ["UPDATE pricing_settings SET percent = 100.0001 WHERE key = 'vat_rate'", 'pricing_settings_vat_rate_check'],
    ["UPDATE pricing_settings SET percent = -1 WHERE key = 'vat_rate'", 'pricing_settings_percent_check'],
    ["INSERT INTO vat_rate_requests VALUES ('019a2b3c-4d5e-7f60-8a9b-0c1d2e3f4a5b', 7.5, 100.0001)", 'vat_rate_requests_percent_check'],
    ["INSERT INTO vat_rate_requests VALUES ('019a2b3c-4d5e-7f60-8a9b-0c1d2e3f4a5b', 7.5, 7.5)", 'vat_rate_requests_percent_check'],
    ['UPDATE vat_rate_requests SET percent = 20', 'insert-only'],
    ['DELETE FROM vat_rate_requests', 'insert-only'],
    ['TRUNCATE vat_rate_requests', 'insert-only'],
]);

it('shows an Admin the VAT rate and asks from the dialog, with every refusal beside its field', function () {
    $this->actingAs($this->admin, 'staff');

    Livewire::test(PricingAndRules::class)
        ->assertSeeInOrder(['Margin floor', 'VAT rate', '7.5%, included in every Selling Price.', 'Platform Markup by Product Range'])
        ->callAction('vat', data: ['vat' => '101', 'reason' => ''])
        ->assertHasActionErrors(['vat', 'reason'])
        ->assertMountedActionModalSeeHtml('href="#pricing-vat-vat"')
        ->assertMountedActionModalSee('There are 2 problems. Nothing was saved.')
        ->setActionData(['vat' => '10', 'reason' => 'The Finance Act'])
        ->callMountedAction()
        ->assertSet('notice', 'Asked a second person to approve this change. VAT rate: 7.5% to 10%. The VAT rate has not changed.')
        ->assertDispatched('console-focus', id: 'pricing-vat-heading')
        ->assertSee('Your change is waiting for a second person')
        ->assertSee('Asked by Ada F. at 10:00 am. The VAT rate has not changed. The request lapses at 10:00 am on 3 Jan 2027.')
        ->assertSee('No Product is on sale with a price, so there is nothing to compare.')
        ->assertSeeHtml('aria-disabled="true" aria-describedby="pricing-vat-off-why"')
        ->assertSee('Off because a change already waits for a second person. Only one waits at a time.')
        ->callAction('withdrawVat', arguments: ['approval' => askedVatId()])
        ->assertSet('notice', 'Withdrew the request. The VAT rate has not changed.')
        ->assertDontSee('waiting for a second person');
});

function askedVatId(): string
{
    return (string) app(PendingApprovals::class)->waitingAbout('pricing.vat_rate', app(PricingRules::class)->vatRate()->id)?->id;
}

it('says a request made meanwhile, from a dialog opened before', function () {
    $this->actingAs($this->second, 'staff');
    $page = Livewire::test(PricingAndRules::class)->mountAction('vat')->setActionData(['vat' => '12', 'reason' => 'A guess']);
    askVat($this->admin);

    $page->callMountedAction()->assertSet('noticeIsRefusal', true)->assertSee('Nothing was asked: Ada F. already asked for a change of the VAT rate at 10:00 am');
});

it('shows Finance the waiting change with a link and no button to ask, and Operations neither', function () {
    $request = askVat($this->admin);
    $this->actingAs($this->finance, 'staff');
    Livewire::test(PricingAndRules::class)
        ->assertActionHidden('vat')->assertActionHidden('withdrawVat')->assertActionVisible('vatHistory')
        ->assertSee('A change is waiting for a second person')->assertSeeHtml('/console/approvals?request='.$request->id)
        ->assertDontSee('Change the VAT rate…');

    $this->actingAs($this->operations, 'staff');
    Livewire::test(PricingAndRules::class)->assertActionHidden('vat')->assertSee('A change is waiting for a second person')->assertDontSee('Open it on the Approvals page');
});

it('shows whoever asked why it was declined, until the VAT rate changes, and the change in History', function () {
    app(DeclineApproval::class)->handle($this->finance, askVat($this->admin)->id, 'Not <i>yet</i> law');
    $page = function (StaffMember $as) {
        $this->actingAs($as, 'staff');

        return Livewire::test(PricingAndRules::class);
    };

    $page($this->admin)->assertSeeInOrder(['Your change was declined', 'VAT rate: 7.5% to 10%', 'Declined by Ngozi A. at 10:00 am', 'Not <i>yet</i> law'])
        ->mountAction('vatHistory')->assertMountedActionModalSee('The VAT rate has not been changed since it was set at 7.5%.');
    $page($this->second)->assertDontSee('Your change was declined');

    app(Clock::class)->advance('1 minute');
    app(ApproveVatRateChange::class)->handle($this->finance, askVat($this->second)->id);
    $page($this->admin)->assertDontSee('Your change was declined')
        ->assertSee('10%, included in every Selling Price.')
        ->mountAction('vatHistory')->assertMountedActionModalSee('VAT percent: from 7.5 to 10')->assertMountedActionModalSee('Asked by: Tolu Kay');
});

it('shows whoever asked that nobody decided it in time, and the other Admin nothing', function () {
    askVat($this->admin);
    app(Clock::class)->set('2027-01-03T09:00:00Z');

    $this->actingAs($this->admin, 'staff');
    Livewire::test(PricingAndRules::class)->assertSeeInOrder(['Your change lapsed', 'VAT rate: 7.5% to 10%', 'Nobody decided it in time.']);
    $this->actingAs($this->second, 'staff');
    Livewire::test(PricingAndRules::class)->assertDontSee('Your change lapsed')->assertDontSee('Nobody decided it in time.');
});

it('stops showing a declined or lapsed request 30 days after it closed', function (bool $declined, string $lastShown, string $gone, string $words) {
    $request = askVat($this->admin);

    if ($declined) {
        app(DeclineApproval::class)->handle($this->finance, $request->id, 'Not yet law');
    }

    $this->actingAs($this->admin, 'staff');
    app(Clock::class)->set($lastShown);
    Livewire::test(PricingAndRules::class)->assertSee($words);
    app(Clock::class)->set($gone);
    Livewire::test(PricingAndRules::class)->assertDontSee($words);
})->with([
    'declined' => [true, '2027-01-26T08:59:59Z', '2027-01-26T09:00:00Z', 'Your change was declined'],
    // Asked on 27 December, it lapsed on 3 January.
    'lapsed' => [false, '2027-02-02T08:59:59Z', '2027-02-02T09:00:00Z', 'Your change lapsed'],
]);

it('refuses to withdraw a request approved meanwhile, naming who approved it', function () {
    $request = askVat($this->admin);
    $this->actingAs($this->admin, 'staff');
    $page = Livewire::test(PricingAndRules::class)->mountAction('withdrawVat', ['approval' => $request->id]);
    app(ApproveVatRateChange::class)->handle($this->finance, $request->id);

    $page->callMountedAction()->assertSet('noticeIsRefusal', true);
    expect($page->get('notice'))->toContain('pproved by Ngozi A.')
        ->and(app(PendingApprovals::class)->find($request->id)?->status->value)->toBe('approved')
        ->and(vatNow())->toBe('10%');
});

it('refuses another kind of request: a waiting Platform Rate change stays as it is', function () {
    app(SetPlatformRate::class)->handle($this->admin, '1,330', 'Our bank', '0', 'The first rate', true);
    $version = (string) app(PlatformRates::class)->inForce()?->versionId;
    $request = app(RequestPlatformRateChange::class)->handle($this->admin, '1,400', 'Our bank', '0', 'The bank moved', $version);

    vatRefusal(ModelNotFoundException::class, fn () => app(ApproveVatRateChange::class)->handle($this->finance, $request->id));
    expect(vatNow())->toBe('7.5%')
        ->and(app(PlatformRates::class)->inForce()?->versionId)->toBe($version)
        ->and(app(PendingApprovals::class)->find($request->id)?->isWaiting())->toBeTrue();
});

it('is decided on the Approvals page, with what Products cost now and after only while it waits', function () {
    app(SetPlatformRate::class)->handle($this->admin, '1,330', 'Our bank', '0', 'The first rate', true);
    OnSale::product($this->admin, 'NVR-0001', '100');
    $request = askVat($this->admin);
    $this->actingAs($this->finance, 'staff');

    Livewire::test(Approvals::class)
        ->assertSeeInOrder(['VAT rate 7.5% to 10%', 'A VAT change always needs two', 'The VAT rate goes from 7.5% to 10%. It is in force at once, and every Selling Price follows.', 'What Products would cost', 'Selling Price of one unit in naira, VAT included, with no discount', 'Product', 'Now', 'After', 'NVR-0001 · Recorder NVR-0001', '₦178,718.75', '₦182,875.00', 'Why two people'])
        ->callAction('approve', arguments: ['approval' => $request->id])
        ->assertSet('notice', 'Approved. The VAT rate is now 10%.')
        ->assertDontSee('What Products would cost');

    expect(vatNow())->toBe('10%');
});
