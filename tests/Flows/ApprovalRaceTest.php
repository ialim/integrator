<?php

use App\Modules\Pricing\Actions\ApprovePlatformRateChange;
use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\RequestPlatformRateChange;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRates;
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
 * Two people decide one waiting change at the same moment, in two real
 * processes ({@see Race}). The first wins, the other is told who and when,
 * and nobody ends in a deadlock.
 */
const APPROVAL_GATE = 'SELECT id FROM pending_approvals FOR UPDATE';

beforeEach(function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The race needs pcntl, which the Docker image and CI have.');
    }

    CommittedDatabase::claim();
    app(Clock::class)->set('2026-12-25T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->asker = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    $this->second = StaffConsole::active($this->admin, StaffRole::Finance, 'Tolu Kay');
    app(SetPlatformRate::class)->handle($this->admin, '1,368', 'Our bank', '0', 'The first rate', true);
    app(Clock::class)->set('2026-12-26T10:40:00Z');
    $this->ask = fn () => app(RequestPlatformRateChange::class)->handle($this->asker, '1,414.50', 'Our bank', '6', 'The bank moved', (string) app(PlatformRates::class)->inForce()?->versionId);
    $this->request = ($this->ask)()->id;
});

afterEach(function () {
    CommittedDatabase::release();
    app(Clock::class)->reset();
});

it('lets the first of two approvals win; the other sees who approved it and when', function () {
    $results = Race::at(APPROVAL_GATE, [
        fn () => app(ApprovePlatformRateChange::class)->handle($this->admin, $this->request),
        fn () => app(ApprovePlatformRateChange::class)->handle($this->second, $this->request),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toBe('Already approved by '.($results[1]['racer'] === 0 ? 'Ada F.' : 'Tolu K.').' at 11:40 am. Nothing else was changed.')
        ->and(DB::table('platform_rate_versions')->count())->toBe(2);
});

it('lets one of an approval and a decline win', function () {
    $results = Race::at(APPROVAL_GATE, [
        fn () => app(ApprovePlatformRateChange::class)->handle($this->admin, $this->request),
        fn () => app(DeclineApproval::class)->handle($this->second, $this->request, 'Not now'),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toStartWith($results[1]['racer'] === 0 ? 'Already approved by Ada F.' : 'Already declined by Tolu K.')
        ->and(DB::table('platform_rate_versions')->count())->toBe($results[1]['racer'] === 0 ? 2 : 1);
});

it('lets one of an approval and the asker\'s withdrawal win, with no deadlock', function () {
    $results = Race::at(APPROVAL_GATE, [
        fn () => app(ApprovePlatformRateChange::class)->handle($this->admin, $this->request),
        fn () => app(WithdrawApproval::class)->handle($this->asker, $this->request),
    ], TransitionRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and(DB::table('platform_rate_versions')->count())->toBe($results[1]['racer'] === 0 ? 2 : 1);
});

it('sets a small rate while the request is declined, with no deadlock', function () {
    $results = Race::at(APPROVAL_GATE, [
        fn () => app(SetPlatformRate::class)->handle($this->admin, '1,370', 'Our bank', '6', 'A small move'),
        fn () => app(DeclineApproval::class)->handle($this->second, $this->request, 'Not now'),
    ], TransitionRefused::class);
    $outcomes = array_column($results, 'outcome', 'racer');

    // The rate is always set. The decline is refused only when the rate came first and lapsed the request.
    expect($outcomes[0])->toBe('saved', json_encode($results))
        ->and($outcomes[1])->toBeIn(['saved', 'refused'], json_encode($results))
        ->and(DB::table('platform_rate_versions')->count())->toBe(2)
        ->and(DB::table('pending_approvals')->where('id', $this->request)->value('status'))->toBe($outcomes[1] === 'saved' ? 'declined' : 'lapsed');
});

it('keeps one request when two people ask at once', function () {
    app(WithdrawApproval::class)->handle($this->asker, $this->request);
    $version = (string) app(PlatformRates::class)->inForce()?->versionId;
    $results = Race::at('SELECT id FROM platform_rates FOR UPDATE', [
        fn () => app(RequestPlatformRateChange::class)->handle($this->asker, '1,420', 'Our bank', '6', 'Up', $version),
        fn () => app(RequestPlatformRateChange::class)->handle($this->second, '1,430', 'Our bank', '6', 'Up', $version),
    ], RateChangeRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toContain('already asked for a change at 11:40 am')
        ->and(DB::table('pending_approvals')->where('status', 'waiting')->count())->toBe(1);
});
