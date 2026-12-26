<?php

use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Supplier bank details (FR-81, AD-27). Rows are only ever inserted: a
 * trigger refuses an edit, a delete and the truncation of a table with rows.
 *
 * - `supplier_bank_details` holds what an Admin asked for, sealed under the
 *   bank-details key. Nothing of it is in clear, not even the currency.
 *   Staff's `pending_approvals` holds the reason, the expiry and how it ended.
 * - `supplier_bank_approvals` puts details in force: the Supplier's highest
 *   version, so one is in force at a time. A foreign key ties it to that
 *   Supplier's details and to whoever asked, and a check refuses the same
 *   person as approver.
 * - `supplier_bank_showings` holds who has shown which details in full, which
 *   an approval needs. The reason code is in the audit trail.
 *
 * "Bank details" joins the onboarding checklist as required; an Admin can
 * change that. No Supplier's approval changes.
 */
return new class extends Migration
{
    private const TABLES = ['supplier_bank_details', 'supplier_bank_approvals', 'supplier_bank_showings'];

    public function up(): void
    {
        Schema::create('supplier_bank_details', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->text('sealed');
            $table->foreignUuid('asked_by')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('asked_at');
            $table->unique(['id', 'supplier_id', 'asked_by']);
        });

        // Laravel's encrypter gives base64: details in clear are refused.
        DB::statement("ALTER TABLE supplier_bank_details ADD CONSTRAINT supplier_bank_details_sealed_check CHECK (length(sealed) >= 100 AND sealed ~ '^[A-Za-z0-9+/]+=*$')");

        Schema::create('supplier_bank_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('details_id')->unique();
            $table->foreignUuid('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->integer('version');
            $table->foreignUuid('asked_by')->constrained('staff_members')->restrictOnDelete();
            $table->foreignUuid('approved_by')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('approved_at');
            $table->unique(['supplier_id', 'version']);
            $table->foreign(['details_id', 'supplier_id', 'asked_by'])->references(['id', 'supplier_id', 'asked_by'])->on('supplier_bank_details')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE supplier_bank_approvals ADD CONSTRAINT supplier_bank_approvals_version_check CHECK (version >= 1)');
        DB::statement('ALTER TABLE supplier_bank_approvals ADD CONSTRAINT supplier_bank_approvals_second_person_check CHECK (approved_by <> asked_by)');

        Schema::create('supplier_bank_showings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('details_id')->constrained('supplier_bank_details')->restrictOnDelete();
            $table->foreignUuid('shown_to')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('shown_at');
            $table->index(['details_id', 'shown_to']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION supplier_bank_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                has_rows boolean := true;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    EXECUTE format('SELECT EXISTS (SELECT 1 FROM %I.%I)', TG_TABLE_SCHEMA, TG_TABLE_NAME) INTO has_rows;
                END IF;

                IF has_rows THEN
                    RAISE EXCEPTION 'Supplier bank details are insert-only: % on % is refused.', TG_OP, TG_TABLE_NAME USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$;
            SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_insert_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION supplier_bank_reject_change()");
        }

        $now = app(Clock::class)->now();

        DB::table('onboarding_checklist_items')->insert([
            'id' => Id::generate(),
            'key' => 'bank_details',
            'required' => true,
            'position' => 110,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('onboarding_checklist_items')->where('key', 'bank_details')->delete();

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        DB::unprepared('DROP FUNCTION IF EXISTS supplier_bank_reject_change()');
    }
};
