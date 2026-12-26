<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * Two people acting at the same moment, in two real processes with their own
 * connections. Each racer must commit, so the test claims
 * {@see CommittedDatabase} and never uses RefreshDatabase.
 */
final class Race
{
    /**
     * Runs both $racers at once. $gate is a SELECT ... FOR UPDATE held until
     * both wait on a lock, so neither can win before the other has begun.
     *
     * @param  array{Closure(): mixed, Closure(): mixed}  $racers
     * @param  class-string<Throwable>  $refusal  what the loser is refused with
     * @return list<array{outcome: string, words: string, racer: int}> sorted by outcome: refused, then saved
     */
    public static function at(string $gate, array $racers, string $refusal): array
    {
        $config = config('database.connections.pgsql');
        $holder = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            (string) $config['username'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $holder->beginTransaction();
        $holder->query($gate);
        DB::disconnect();
        $files = $pids = [];

        foreach ($racers as $number => $racer) {
            $files[] = $file = (string) tempnam(sys_get_temp_dir(), 'race');
            $pid = pcntl_fork();

            if ($pid === 0) {
                // The child: its own connection, then out without the test runner's shutdown.
                try {
                    DB::reconnect();
                    $racer();
                    $result = ['outcome' => 'saved', 'words' => ''];
                } catch (Throwable $e) {
                    $result = $e instanceof $refusal
                        ? ['outcome' => 'refused', 'words' => $e->getMessage()]
                        : ['outcome' => 'error', 'words' => $e::class.': '.$e->getMessage()];
                }

                file_put_contents($file, json_encode([...$result, 'racer' => $number]));
                posix_kill(posix_getpid(), SIGKILL);
            }

            $pids[] = $pid;
        }

        $waiting = 0;

        for ($i = 0; $i < 200 && $waiting < 2; $i++) {
            usleep(100_000);
            $count = $holder->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'");
            $waiting = $count === false ? 0 : (int) $count->fetchColumn();
        }

        $holder->commit();

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true), $files);
        array_map('unlink', $files);
        usort($results, fn (array $a, array $b): int => $a['outcome'] <=> $b['outcome']);
        DB::reconnect();

        expect($waiting)->toBe(2, 'both racers were waiting on a lock at the same moment');

        return $results;
    }
}
