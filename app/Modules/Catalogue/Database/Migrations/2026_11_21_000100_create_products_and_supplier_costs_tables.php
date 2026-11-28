<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Products and their Supplier Costs (FR-12, FR-14). A Product is saved as a
 * Draft with only its SKU, name and Product Range; every other field may be
 * missing until Story 2.4 decides what going live needs. A SKU is unique
 * whatever its case and never changes once saved, here as well as in the
 * Action. A yes-or-no answer is NULL until someone answers it.
 *
 * A Supplier Cost is one Product's cost from one Supplier, in USD to four
 * decimal places, above zero, with the date it was set. One row per pair:
 * a change replaces the cost and its date, and the audit trail keeps the
 * earlier ones. The Active Supplier is Admin's (Stories 2.4 and 2.16).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('sku', 64);
            $table->string('name', 200);
            $table->string('brand', 120)->nullable();
            $table->string('model', 120)->nullable();
            $table->foreignUuid('product_range_id')->constrained('product_ranges')->restrictOnDelete();
            $table->string('unit_of_measure', 16)->nullable();
            $table->integer('pack_size')->nullable();
            $table->decimal('weight_kg', 10, 3)->nullable();
            $table->decimal('length_cm', 8, 1)->nullable();
            $table->decimal('width_cm', 8, 1)->nullable();
            $table->decimal('height_cm', 8, 1)->nullable();
            $table->boolean('is_serialised')->nullable();
            $table->string('serial_format', 120)->nullable();
            $table->smallInteger('warranty_months')->nullable();
            $table->boolean('warranty_none')->default(false);
            $table->integer('doa_window_days')->nullable();
            $table->string('compliance_reference', 120)->nullable();
            $table->boolean('is_special_order')->nullable();
            $table->boolean('is_end_of_life')->nullable();
            $table->boolean('is_refurbished_or_demo')->nullable();
            $table->boolean('is_software_or_licence')->nullable();
            $table->text('description')->nullable();
            $table->integer('lead_time_days')->nullable();
            $table->string('status', 16);
            $table->foreignUuid('active_supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE products ADD CONSTRAINT products_sku_check CHECK (sku = btrim(sku) AND sku <> '')");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_name_check CHECK (name = btrim(name) AND name <> '')");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_status_check CHECK (status IN ('draft'))");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_unit_check CHECK (unit_of_measure IN ('each', 'metre', 'box', 'pack', 'roll', 'pair', 'set'))");
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_pack_size_check CHECK (pack_size BETWEEN 1 AND 99999)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_measures_check CHECK (weight_kg > 0 AND length_cm > 0 AND width_cm > 0 AND height_cm > 0)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_warranty_check CHECK (warranty_months IS NULL OR (warranty_months BETWEEN 1 AND 999 AND NOT warranty_none))');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_doa_window_days_check CHECK (doa_window_days BETWEEN 1 AND 9999)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_lead_time_days_check CHECK (lead_time_days BETWEEN 0 AND 9999)');
        DB::statement('CREATE UNIQUE INDEX products_sku_unique ON products (upper(sku))');

        // A saved SKU never changes, whoever writes the row.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION products_sku_unchanged() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.sku IS DISTINCT FROM OLD.sku THEN
                    RAISE EXCEPTION 'A SKU cannot change once saved.' USING ERRCODE = 'check_violation';
                END IF;

                RETURN NEW;
            END
            $$;

            CREATE TRIGGER products_sku_unchanged BEFORE UPDATE OF sku ON products
                FOR EACH ROW EXECUTE FUNCTION products_sku_unchanged();
            SQL);

        Schema::create('supplier_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignUuid('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->decimal('cost_usd', 14, 4);
            $table->date('set_on');
            $table->timestampsTz();
            $table->unique(['product_id', 'supplier_id']);
        });

        DB::statement('ALTER TABLE supplier_costs ADD CONSTRAINT supplier_costs_cost_usd_check CHECK (cost_usd > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_costs');
        Schema::dropIfExists('products');
        DB::unprepared('DROP FUNCTION IF EXISTS products_sku_unchanged()');
    }
};
