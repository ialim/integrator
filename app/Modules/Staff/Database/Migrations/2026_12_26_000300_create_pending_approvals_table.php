<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Changes that need a second person (AD-23), of every kind: who asked, when
 * and why, until when it waits, and how it ended. What was asked is the
 * declaring module's own record, named by `change_id`; `about_id` names the
 * record it is about. Neither has a foreign key, because the kind decides
 * which table each is in.
 *
 * The database holds the two-person rule itself: whoever approved or declined
 * is not whoever asked. One change of a kind waits about a record at a time.
 * A trigger refuses an edit of what was asked, any change to a closed row and
 * any delete; an empty table may be truncated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 100);
            $table->uuid('about_id');
            $table->uuid('change_id')->unique();
            $table->foreignUuid('requested_by')->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('requested_at');
            $table->text('reason');
            $table->timestampTz('expires_at');
            $table->string('status', 20);
            $table->foreignUuid('closed_by')->nullable()->constrained('staff_members')->restrictOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->text('closing_note')->nullable();
            $table->index(['kind', 'about_id', 'requested_by', 'requested_at']);
        });

        foreach ([
            'status' => "status IN ('waiting', 'approved', 'declined', 'withdrawn', 'lapsed')",
            'reason' => "btrim(reason) <> ''",
            'expires_at' => 'expires_at > requested_at',
            'waiting' => "(status = 'waiting') = (closed_at IS NULL) AND (status <> 'waiting' OR (closed_by IS NULL AND closing_note IS NULL))",
            'second_person' => "status NOT IN ('approved', 'declined') OR (closed_by IS NOT NULL AND closed_by <> requested_by)",
            'withdrawn' => "status <> 'withdrawn' OR (closed_by IS NOT NULL AND closed_by = requested_by)",
            'lapsed' => "status <> 'lapsed' OR closed_by IS NULL",
            'closed_at' => "status NOT IN ('approved', 'declined', 'withdrawn') OR closed_at < expires_at",
            'closing_note' => "status NOT IN ('declined', 'lapsed') OR (closing_note IS NOT NULL AND btrim(closing_note) <> '')",
        ] as $rule => $check) {
            DB::statement("ALTER TABLE pending_approvals ADD CONSTRAINT pending_approvals_{$rule}_check CHECK ({$check})");
        }

        DB::statement("CREATE UNIQUE INDEX pending_approvals_one_waiting_unique ON pending_approvals (kind, about_id) WHERE status = 'waiting'");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pending_approval_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    IF EXISTS (SELECT 1 FROM pending_approvals) THEN
                        RAISE EXCEPTION 'A two-person change is kept: TRUNCATE is refused.' USING ERRCODE = 'check_violation';
                    END IF;

                    RETURN NULL;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'A two-person change is kept: DELETE is refused.' USING ERRCODE = 'check_violation';
                END IF;

                IF OLD.status <> 'waiting' THEN
                    RAISE EXCEPTION 'A two-person change that is % is final.', OLD.status USING ERRCODE = 'check_violation';
                END IF;

                IF (NEW.id, NEW.kind, NEW.about_id, NEW.change_id, NEW.requested_by, NEW.requested_at, NEW.reason, NEW.expires_at)
                    IS DISTINCT FROM (OLD.id, OLD.kind, OLD.about_id, OLD.change_id, OLD.requested_by, OLD.requested_at, OLD.reason, OLD.expires_at) THEN
                    RAISE EXCEPTION 'What was asked of a second person cannot be edited.' USING ERRCODE = 'check_violation';
                END IF;

                RETURN NEW;
            END
            $$;
            SQL);
        DB::unprepared('CREATE TRIGGER pending_approvals_keep_rows BEFORE UPDATE OR DELETE ON pending_approvals FOR EACH ROW EXECUTE FUNCTION pending_approval_reject_change()');
        DB::unprepared('CREATE TRIGGER pending_approvals_keep_table BEFORE TRUNCATE ON pending_approvals FOR EACH STATEMENT EXECUTE FUNCTION pending_approval_reject_change()');
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_approvals');
        DB::unprepared('DROP FUNCTION IF EXISTS pending_approval_reject_change()');
    }
};
