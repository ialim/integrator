<?php

use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A Supplier's papers (FR-81, AD-14): one row per version, each one upload
 * (Shared's). A paper is its Supplier, type and `name_key` (the name in lower
 * case, empty when it has none). A row is Incoming, with no version, until
 * its checks pass; then it takes the next version and is the paper's one
 * Current version. Its stored bytes are named by the upload under evidence/,
 * and their hash is kept here. Who added, replaced and withdrew it is on the
 * row, because the row is the record.
 *
 * Five document items join the onboarding checklist. The agreement and the
 * CAC and TIN certificates start as required; Admin can change any of them.
 * No Supplier's approval changes.
 */
return new class extends Migration
{
    private const ITEMS = [
        'signed_agreement' => true,
        'cac_certificate' => true,
        'tin_certificate' => true,
        'son_ncc_certificate' => false,
        'distributor_letter' => false,
    ];

    public function up(): void
    {
        Schema::create('supplier_papers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignUuid('upload_id')->unique()->constrained('uploads')->restrictOnDelete();
            $table->string('type', 32);
            $table->string('name', 120)->nullable();
            $table->text('name_key');
            $table->integer('version')->nullable();
            $table->string('status', 16);
            $table->date('signed_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->bigInteger('bytes')->nullable();
            $table->string('content_type', 40)->nullable();
            $table->foreignUuid('added_by')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('filed_at')->nullable();
            $table->foreignUuid('replaced_by')->nullable()->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('replaced_at')->nullable();
            $table->foreignUuid('withdrawn_by')->nullable()->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->text('withdrawn_reason')->nullable();

            // Empty versions are distinct, so a paper may have several uploads on their way.
            $table->unique(['supplier_id', 'type', 'name_key', 'version']);
        });

        DB::statement("CREATE UNIQUE INDEX supplier_papers_one_current ON supplier_papers (supplier_id, type, name_key) WHERE status = 'current'");

        foreach ([
            'type' => "type IN ('signed_agreement', 'cac_certificate', 'tin_certificate', 'son_ncc_certificate', 'distributor_letter', 'other')",
            'status' => "status IN ('incoming', 'current', 'replaced', 'withdrawn')",
            'name' => "CASE WHEN type IN ('signed_agreement', 'cac_certificate', 'tin_certificate')
                THEN name IS NULL AND name_key = ''
                ELSE name IS NOT NULL AND name = btrim(name) AND name <> '' AND name_key <> '' END",
            'signed_on' => "(type = 'signed_agreement') = (signed_on IS NOT NULL)",
            'expires_on' => "type NOT IN ('son_ncc_certificate', 'distributor_letter') OR expires_on IS NOT NULL",
            'filed' => "CASE WHEN status = 'incoming'
                THEN num_nonnulls(version, sha256, bytes, content_type, filed_at) = 0
                ELSE num_nulls(version, sha256, bytes, content_type, filed_at) = 0
                    AND version >= 1 AND bytes >= 1 AND sha256 ~ '^[0-9a-f]{64}$'
                    AND content_type IN ('application/pdf', 'image/jpeg', 'image/png') END",
            'replaced' => "CASE WHEN status = 'replaced'
                THEN num_nulls(replaced_by, replaced_at) = 0
                ELSE num_nonnulls(replaced_by, replaced_at) = 0 END",
            'withdrawn' => "CASE WHEN status = 'withdrawn'
                THEN num_nulls(withdrawn_by, withdrawn_at, withdrawn_reason) = 0 AND btrim(withdrawn_reason) <> ''
                ELSE num_nonnulls(withdrawn_by, withdrawn_at, withdrawn_reason) = 0 END",
        ] as $rule => $check) {
            DB::statement("ALTER TABLE supplier_papers ADD CONSTRAINT supplier_papers_{$rule}_check CHECK ({$check})");
        }

        $now = app(Clock::class)->now();
        $position = 60;

        foreach (self::ITEMS as $key => $required) {
            DB::table('onboarding_checklist_items')->insert([
                'id' => Id::generate(),
                'key' => $key,
                'required' => $required,
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $position += 10;
        }
    }

    public function down(): void
    {
        DB::table('onboarding_checklist_items')->whereIn('key', array_keys(self::ITEMS))->delete();
        Schema::dropIfExists('supplier_papers');
    }
};
