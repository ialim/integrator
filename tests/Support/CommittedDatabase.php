<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The test database for a test that must commit, because it races real
 * processes, so it cannot use RefreshDatabase. Without that trait a parallel
 * run gives every worker the same database, so such tests take turns: each
 * one claims it, freshly migrated, and releases it when done.
 */
final class CommittedDatabase
{
    /** @var resource|null */
    private static $turn = null;

    public static function claim(): void
    {
        $turn = fopen(sys_get_temp_dir().'/integrator-committed-database.lock', 'c');

        if ($turn === false || ! flock($turn, LOCK_EX)) {
            throw new RuntimeException('The committed test database could not be claimed.');
        }

        self::$turn = $turn;
        Artisan::call('migrate:fresh');
        RefreshDatabaseState::$migrated = true;
    }

    /** Marks the database for a fresh migration, since what was committed stays, and ends the turn. */
    public static function release(): void
    {
        if (self::$turn === null) {
            return;
        }

        DB::reconnect();
        RefreshDatabaseState::$migrated = false;
        flock(self::$turn, LOCK_UN);
        fclose(self::$turn);
        self::$turn = null;
    }
}
