<?php

use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedDatabase;
use Tests\Support\Race;
use Tests\Support\StaffConsole;

/*
 * Two people change or reconfirm the Platform Rate at the same moment, in two
 * real processes with their own connections. No RefreshDatabase: each racer
 * must commit. {@see CommittedDatabase} gives each test a freshly
 * migrated database.
 */

const RATE_GATE = 'SELECT id FROM platform_rates FOR UPDATE';

beforeEach(function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The race needs pcntl, which the Docker image and CI have.');
    }

    CommittedDatabase::claim();
    app(Clock::class)->set('2026-12-25T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    app(SetPlatformRate::class)->handle($this->admin, '1,000', 'Our bank', '0', 'The first rate', true);
    app(Clock::class)->set('2026-12-26T09:00:00Z');
});

afterEach(function () {
    CommittedDatabase::release();
    app(Clock::class)->reset();
});

it('judges the second of two changes against the first\'s result', function () {
    // Each is 2% from the rate both saw, but 4% from the other.
    $results = Race::at(RATE_GATE, [
        fn () => app(SetPlatformRate::class)->handle($this->finance, '1,020', 'Our bank', '0', 'Up'),
        fn () => app(SetPlatformRate::class)->handle($this->admin, '980', 'Our bank', '0', 'Down'),
    ], RateChangeRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toContain('the rate in force')
        ->and(DB::table('platform_rate_versions')->count())->toBe(2);
});

it('records one reconfirmation when two people press at once, and tells the other who and when', function () {
    $version = app(PlatformRates::class)->inForce()?->versionId;
    $results = Race::at(RATE_GATE, [
        fn () => app(ReconfirmPlatformRate::class)->handle($this->finance, $version),
        fn () => app(ReconfirmPlatformRate::class)->handle($this->admin, $version),
    ], RateChangeRefused::class);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toMatch('/the rate was reconfirmed today at 10:00 am by (Ngozi A|Ada F)\./')
        ->and(DB::table('platform_rate_reconfirmations')->count())->toBe(1);
});
