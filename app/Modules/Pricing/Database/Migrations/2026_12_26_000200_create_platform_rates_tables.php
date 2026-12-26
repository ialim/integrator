<?php

use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The Platform Rate (FR-20): naira to one US dollar, for the whole platform.
 *
 * - `platform_rates` holds one row, inserted here, that points at the version
 *   in force. Actions lock it, because versions are only ever inserted.
 * - `platform_rate_versions` holds every rate ever set, each with the one it
 *   replaced, its source, spread and reason, and who set it and when.
 * - `platform_rate_reconfirmations` holds one row for each Lagos day on which
 *   somebody reconfirmed a rate without changing it.
 *
 * A trigger refuses UPDATE, DELETE and TRUNCATE on the last two. An empty
 * table may be truncated: there is nothing to lose. Rates are stored as
 * numeric(12,4) and typed with at most 2 decimals, which a check holds.
 */
return new class extends Migration
{
    private const RECORDS = ['platform_rate_versions', 'platform_rate_reconfirmations'];

    public function up(): void
    {
        Schema::create('platform_rate_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->integer('version')->unique();
            $table->decimal('previous_rate', 12, 4)->nullable();
            $table->decimal('rate', 12, 4);
            $table->string('source', 200);
            $table->decimal('spread', 12, 4);
            $table->text('reason');
            $table->boolean('is_override');
            $table->foreignUuid('set_by')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('set_at')->index();
        });

        Schema::create('platform_rate_reconfirmations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('version_id')->constrained('platform_rate_versions')->restrictOnDelete();
            $table->date('lagos_day')->unique();
            $table->foreignUuid('reconfirmed_by')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('reconfirmed_at');
        });

        Schema::create('platform_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('is_only_row')->default(true)->unique();
            $table->foreignUuid('version_in_force_id')->nullable()->constrained('platform_rate_versions')->restrictOnDelete();
            $table->timestampsTz();
        });

        foreach ([
            'version' => 'version >= 1 AND (version = 1) = (previous_rate IS NULL)',
            'rate' => 'rate > 0 AND rate = round(rate, 2)',
            'previous_rate' => 'previous_rate > 0 AND previous_rate <> rate',
            'spread' => 'spread >= 0 AND spread = round(spread, 2)',
            'source' => "source = btrim(source) AND source <> ''",
            'reason' => "btrim(reason) <> ''",
            'is_override' => 'NOT is_override OR previous_rate IS NOT NULL',
        ] as $rule => $check) {
            DB::statement("ALTER TABLE platform_rate_versions ADD CONSTRAINT platform_rate_versions_{$rule}_check CHECK ({$check})");
        }

        DB::statement("ALTER TABLE platform_rate_reconfirmations ADD CONSTRAINT platform_rate_reconfirmations_lagos_day_check CHECK (lagos_day = (reconfirmed_at AT TIME ZONE 'Africa/Lagos')::date)");
        DB::statement('ALTER TABLE platform_rates ADD CONSTRAINT platform_rates_is_only_row_check CHECK (is_only_row)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION platform_rate_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                has_rows boolean := true;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    EXECUTE format('SELECT EXISTS (SELECT 1 FROM %I.%I)', TG_TABLE_SCHEMA, TG_TABLE_NAME) INTO has_rows;
                END IF;

                IF has_rows THEN
                    RAISE EXCEPTION 'The Platform Rate history is insert-only: % on % is refused.', TG_OP, TG_TABLE_NAME USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$;
            SQL);

        foreach (self::RECORDS as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_insert_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION platform_rate_reject_change()");
        }

        $now = app(Clock::class)->now();

        DB::table('platform_rates')->insert(['id' => Id::generate(), 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_rates');
        Schema::dropIfExists('platform_rate_reconfirmations');
        Schema::dropIfExists('platform_rate_versions');
        DB::unprepared('DROP FUNCTION IF EXISTS platform_rate_reject_change()');
    }
};
