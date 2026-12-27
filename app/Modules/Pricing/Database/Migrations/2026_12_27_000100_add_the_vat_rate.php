<?php

use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The VAT rate (FR-19, AD-23), included in every Selling Price.
 *
 * - `pricing_settings` gains its row, inserted here once at 7.5%, held from 0
 *   to 100 by a check. After that only the ApproveVatRateChange Action
 *   changes it.
 * - `vat_rate_requests` holds what was asked and the rate it was asked
 *   against. Staff's `pending_approvals` holds who asked, when, the reason,
 *   the expiry and how it ended, and refuses one person as both. Rows are
 *   only ever inserted, which a trigger holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE pricing_settings DROP CONSTRAINT pricing_settings_key_check');
        DB::statement("ALTER TABLE pricing_settings ADD CONSTRAINT pricing_settings_key_check CHECK (key IN ('margin_floor', 'vat_rate'))");
        DB::statement("ALTER TABLE pricing_settings ADD CONSTRAINT pricing_settings_vat_rate_check CHECK (key <> 'vat_rate' OR percent <= 100)");

        $now = app(Clock::class)->now();

        DB::table('pricing_settings')->insert([
            'id' => Id::generate(),
            'key' => 'vat_rate',
            'percent' => '7.5000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::create('vat_rate_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->decimal('against_percent', 7, 4);
            $table->decimal('percent', 7, 4);
        });

        DB::statement('ALTER TABLE vat_rate_requests ADD CONSTRAINT vat_rate_requests_percent_check CHECK (percent BETWEEN 0 AND 100 AND against_percent BETWEEN 0 AND 100 AND percent <> against_percent)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION vat_rate_requests_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                has_rows boolean := true;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    SELECT EXISTS (SELECT 1 FROM vat_rate_requests) INTO has_rows;
                END IF;

                IF has_rows THEN
                    RAISE EXCEPTION 'What was asked is insert-only: % on vat_rate_requests is refused.', TG_OP USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$;
            SQL);
        DB::unprepared('CREATE TRIGGER vat_rate_requests_insert_only BEFORE UPDATE OR DELETE OR TRUNCATE ON vat_rate_requests FOR EACH STATEMENT EXECUTE FUNCTION vat_rate_requests_reject_change()');
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_rate_requests');
        DB::unprepared('DROP FUNCTION IF EXISTS vat_rate_requests_reject_change()');
        DB::table('pricing_settings')->where('key', 'vat_rate')->delete();
        DB::statement('ALTER TABLE pricing_settings DROP CONSTRAINT pricing_settings_vat_rate_check');
        DB::statement('ALTER TABLE pricing_settings DROP CONSTRAINT pricing_settings_key_check');
        DB::statement("ALTER TABLE pricing_settings ADD CONSTRAINT pricing_settings_key_check CHECK (key IN ('margin_floor'))");
    }
};
