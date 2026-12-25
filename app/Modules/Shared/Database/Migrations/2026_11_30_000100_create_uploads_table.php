<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Files on their way in (AD-14). One row per upload intent, unique per person
 * and idempotency key, so a retried intent finds the same upload. The server
 * chooses `storage_key`, always under quarantine/. A refused upload keeps one
 * plain sentence saying why. `discarded_at` is set when its record was
 * removed, and `object_cleared_at` once nothing is left of it in quarantine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('purpose', 60);
            $table->string('owner_type', 20);
            $table->uuid('owner_id');
            $table->string('idempotency_key', 100);
            $table->string('storage_key', 100)->unique();
            $table->text('multipart_id')->nullable();
            $table->string('file_name', 255);
            $table->unsignedBigInteger('declared_size');
            $table->unsignedBigInteger('size')->nullable();
            $table->string('status', 20);
            $table->text('refusal')->nullable();
            $table->timestampTz('upload_started_at');
            $table->timestampTz('checking_at')->nullable();
            $table->timestampTz('settled_at')->nullable();
            $table->timestampTz('discarded_at')->nullable();
            $table->timestampTz('object_cleared_at')->nullable();

            $table->unique(['owner_type', 'owner_id', 'idempotency_key']);
        });

        DB::statement("ALTER TABLE uploads ADD CONSTRAINT uploads_status_check CHECK (status IN ('uploading', 'checking', 'ready', 'refused', 'unchecked'))");
        DB::statement("ALTER TABLE uploads ADD CONSTRAINT uploads_refusal_check CHECK ((status = 'refused') = (refusal IS NOT NULL AND btrim(refusal) <> ''))");
        DB::statement("ALTER TABLE uploads ADD CONSTRAINT uploads_storage_key_check CHECK (storage_key LIKE 'quarantine/%')");
        DB::statement("ALTER TABLE uploads ADD CONSTRAINT uploads_checking_check CHECK ((status = 'uploading') = (checking_at IS NULL))");
        DB::statement("ALTER TABLE uploads ADD CONSTRAINT uploads_settled_check CHECK ((status IN ('ready', 'refused', 'unchecked')) = (settled_at IS NOT NULL))");
        DB::statement('CREATE INDEX uploads_to_clear_index ON uploads (upload_started_at) WHERE object_cleared_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('uploads');
    }
};
