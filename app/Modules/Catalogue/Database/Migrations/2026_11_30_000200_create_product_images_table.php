<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A Product's photos (FR-12), each one upload (Shared's). `position` orders
 * them: the first ready one is the main photo, and "Make main" moves one
 * before the rest. Once its checks pass, a photo has three WebP derivatives,
 * each kept by the SHA-256 of its bytes under media/; all three or none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignUuid('upload_id')->unique()->constrained('uploads')->restrictOnDelete();
            $table->integer('position');
            $table->text('add_reason')->nullable();
            $table->char('media_320', 64)->nullable()->index();
            $table->char('media_640', 64)->nullable()->index();
            $table->char('media_1280', 64)->nullable()->index();
            $table->timestampTz('created_at');

            $table->unique(['product_id', 'position']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE product_images ADD CONSTRAINT product_images_media_check CHECK (
                (media_320 IS NULL AND media_640 IS NULL AND media_1280 IS NULL)
                OR (media_320 IS NOT NULL AND media_640 IS NOT NULL AND media_1280 IS NOT NULL
                    AND media_320 ~ '^[0-9a-f]{64}$' AND media_640 ~ '^[0-9a-f]{64}$' AND media_1280 ~ '^[0-9a-f]{64}$')
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
    }
};
