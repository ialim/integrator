<?php

use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedDatabase;
use Tests\Support\StaffConsole;

/*
 * Two people change or reconfirm the Platform Rate at the same moment, in two
 * real processes with their own connections. No RefreshDatabase: each racer
 * must commit. {@see CommittedDatabase} gives each test a freshly
 * migrated database.
 */

/**
 * Runs both $racers at once, each held at the rate's lock until both wait there.
 *
 * @param  list<Closure(): mixed>  $racers
 * @return list<array{outcome: string, words: string}> sorted by outcome
 */
function raceAtTheRate(array $racers): array
{
    $config = config('database.connections.pgsql');
    $gate = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
        (string) $config['username'],
        (string) $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $gate->beginTransaction();
    $gate->query('SELECT id FROM platform_rates FOR UPDATE');
    DB::disconnect();
    $files = $pids = [];

    foreach ($racers as $racer) {
        $files[] = $file = (string) tempnam(sys_get_temp_dir(), 'rate-race');
        $pid = pcntl_fork();

        if ($pid === 0) {
            // The child: its own connection, then out without the test runner's shutdown.
            try {
                DB::reconnect();
                $racer();
                $result = ['outcome' => 'saved', 'words' => ''];
            } catch (RateChangeRefused $e) {
                $result = ['outcome' => 'refused', 'words' => $e->getMessage()];
            } catch (Throwable $e) {
                $result = ['outcome' => 'error', 'words' => $e::class.': '.$e->getMessage()];
            }

            file_put_contents($file, json_encode($result));
            posix_kill(posix_getpid(), SIGKILL);
        }

        $pids[] = $pid;
    }

    $waiting = 0;

    for ($i = 0; $i < 200 && $waiting < 2; $i++) {
        usleep(100_000);
        $waiting = (int) $gate->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'")->fetchColumn();
    }

    $gate->commit();

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $results = array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true), $files);
    array_map('unlink', $files);
    usort($results, fn (array $a, array $b): int => $a['outcome'] <=> $b['outcome']);
    DB::reconnect();

    expect($waiting)->toBe(2, 'both racers were waiting on the lock at the same moment');

    return $results;
}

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
    $results = raceAtTheRate([
        fn () => app(SetPlatformRate::class)->handle($this->finance, '1,020', 'Our bank', '0', 'Up'),
        fn () => app(SetPlatformRate::class)->handle($this->admin, '980', 'Our bank', '0', 'Down'),
    ]);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toContain('the rate in force')
        ->and(DB::table('platform_rate_versions')->count())->toBe(2);
});

it('records one reconfirmation when two people press at once, and tells the other who and when', function () {
    $version = app(PlatformRates::class)->inForce()?->versionId;
    $results = raceAtTheRate([
        fn () => app(ReconfirmPlatformRate::class)->handle($this->finance, $version),
        fn () => app(ReconfirmPlatformRate::class)->handle($this->admin, $version),
    ]);

    expect(array_column($results, 'outcome'))->toBe(['refused', 'saved'], json_encode($results))
        ->and($results[0]['words'])->toMatch('/the rate was reconfirmed today at 10:00 am by (Ngozi A|Ada F)\./')
        ->and(DB::table('platform_rate_reconfirmations')->count())->toBe(1);
});
