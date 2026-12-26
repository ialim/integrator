<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A Platform Rate change that needs a second person (FR-20, AD-23).
 *
 * - `platform_rate_requests` holds what was asked: the rate, its source and
 *   spread, the version in force it was asked against, and why it needs two.
 *   Staff's `pending_approvals` holds who asked, when, the reason, the expiry
 *   and how it ended. Rows are only ever inserted, held by the trigger the
 *   rate history uses.
 * - `platform_rate_versions` gains who approved a version; `set_by` is then
 *   who asked. A check refuses the same person as both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_rate_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('against_version_id')->constrained('platform_rate_versions')->restrictOnDelete();
            $table->decimal('rate', 12, 4);
            $table->string('source', 200);
            $table->decimal('spread', 12, 4);
            $table->text('why_two');
        });

        foreach ([
            'rate' => 'rate > 0 AND rate = round(rate, 2)',
            'spread' => 'spread >= 0 AND spread = round(spread, 2)',
            'source' => "source = btrim(source) AND source <> ''",
            'why_two' => "btrim(why_two) <> ''",
        ] as $rule => $check) {
            DB::statement("ALTER TABLE platform_rate_requests ADD CONSTRAINT platform_rate_requests_{$rule}_check CHECK ({$check})");
        }

        DB::unprepared('CREATE TRIGGER platform_rate_requests_insert_only BEFORE UPDATE OR DELETE OR TRUNCATE ON platform_rate_requests FOR EACH STATEMENT EXECUTE FUNCTION platform_rate_reject_change()');

        Schema::table('platform_rate_versions', function (Blueprint $table) {
            $table->foreignUuid('approved_by')->nullable()->constrained('staff_members')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE platform_rate_versions ADD CONSTRAINT platform_rate_versions_approved_by_check CHECK (approved_by IS NULL OR (approved_by <> set_by AND previous_rate IS NOT NULL AND NOT is_override))');
    }

    public function down(): void
    {
        Schema::table('platform_rate_versions', function (Blueprint $table) {
            $table->dropColumn('approved_by');
        });
        Schema::dropIfExists('platform_rate_requests');
    }
};
