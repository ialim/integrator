<?php

use App\Modules\Pricing\Actions\ApproveVatRateChange;
use App\Modules\Pricing\Actions\RequestVatRateChange;
use App\Modules\Pricing\Actions\VatChangeRefused;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Models\StaffRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedDatabase;
use Tests\Support\Race;
use Tests\Support\StaffConsole;

/*
 * Two people act on the VAT rate at the same moment, in two real processes
 * ({@see Race}). One wins, the other is told, and nobody ends in a deadlock.
 */
const VAT_APPROVAL_GATE = 'SELECT id FROM pending_approvals FOR UPDATE';

beforeEach(function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The race needs pcntl, which the Docker image and CI have.');
    }

    CommittedDatabase::claim();
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->second = StaffConsole::active($this->admin, StaffRole::Admin, 'Tolu Kay');
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
});

afterEach(function () {
    CommittedDatabase::release();
    app(Clock::class)->reset();
});

it('lets the first of two decisions on a VAT change win; the other sees who and when', function () {
    $request = app(RequestVatRateChange::class)->handle($this->admin, '10', 'The Finance Act')->id;
    $results = Race::at(VAT_APPROVAL_GATE, [
        fn () => app(ApproveVatRateChange::class)->handle($this->second, $request),
        fn () => app(DeclineApproval::class)->handle($this->finance, $request, 'Not yet'),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toStartWith($results[1]['racer'] === 0 ? 'Already approved by Tolu K.' : 'Already declined by Ngozi A.')
        ->and(app(PricingRules::class)->vatRate()->words())->toBe($results[1]['racer'] === 0 ? '10%' : '7.5%');
});

it('lets one of an approval and the asker\'s withdrawal win, with no deadlock', function () {
    $request = app(RequestVatRateChange::class)->handle($this->admin, '10', 'The Finance Act')->id;
    $results = Race::at(VAT_APPROVAL_GATE, [
        fn () => app(ApproveVatRateChange::class)->handle($this->finance, $request),
        fn () => app(WithdrawApproval::class)->handle($this->admin, $request),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and(app(PricingRules::class)->vatRate()->words())->toBe($results[1]['racer'] === 0 ? '10%' : '7.5%');
});

it('keeps one request when two Admins ask at once', function () {
    $results = Race::at('SELECT id FROM pricing_settings FOR UPDATE', [
        fn () => app(RequestVatRateChange::class)->handle($this->admin, '10', 'The Finance Act'),
        fn () => app(RequestVatRateChange::class)->handle($this->second, '12', 'The Finance Act'),
    ], VatChangeRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toContain('already asked for a change of the VAT rate at 10:00 am')
        ->and(DB::table('pending_approvals')->where('status', 'waiting')->count())->toBe(1)
        ->and(DB::table('vat_rate_requests')->count())->toBe(1);
});
