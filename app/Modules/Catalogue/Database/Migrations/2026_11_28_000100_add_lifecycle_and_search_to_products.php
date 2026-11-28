<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A Product's lifecycle and its search (FR-12, FR-14, AD-17). A Product runs
 * draft → active → discontinued, and an active one may carry the quarantine
 * flag, with the reason it was set. Only an active Product is quarantined,
 * and a quarantined one always has its reason.
 *
 * What going live needs that a row can say is also held here: an active or
 * discontinued Product has its serialised answer, a Warranty Period or
 * "None", all four returnability answers and an Active Supplier. Whether its
 * range needs a compliance reference, and whether the Active Supplier's cost
 * is above zero, sit in other rows: the Actions check those under lock.
 *
 * Search uses pg_trgm over the SKU, name, brand and model, each with a GIN
 * trigram index, so a near SKU or a one-letter typo still finds the Product.
 */
return new class extends Migration
{
    private const SEARCHED = ['sku', 'name', 'brand', 'model'];

    public function up(): void
    {
        DB::statement('ALTER TABLE products ADD COLUMN quarantined boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE products ADD COLUMN quarantine_reason text NULL');

        DB::statement('ALTER TABLE products DROP CONSTRAINT products_status_check');
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_status_check CHECK (status IN ('draft', 'active', 'discontinued'))");
        DB::statement(<<<'SQL'
            ALTER TABLE products ADD CONSTRAINT products_quarantine_check CHECK (
                (NOT quarantined AND quarantine_reason IS NULL)
                OR (quarantined AND status = 'active' AND quarantine_reason IS NOT NULL AND btrim(quarantine_reason) <> '')
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE products ADD CONSTRAINT products_live_check CHECK (
                status = 'draft'
                OR (
                    is_serialised IS NOT NULL
                    AND (warranty_none OR warranty_months IS NOT NULL)
                    AND is_special_order IS NOT NULL
                    AND is_end_of_life IS NOT NULL
                    AND is_refurbished_or_demo IS NOT NULL
                    AND is_software_or_licence IS NOT NULL
                    AND active_supplier_id IS NOT NULL
                )
            )
            SQL);

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        foreach (self::SEARCHED as $column) {
            DB::statement("CREATE INDEX products_{$column}_trgm ON products USING gin ({$column} gin_trgm_ops)");
        }
    }

    public function down(): void
    {
        // Before 2.4 a Product could only be a draft: refuse rather than fail half-way.
        if (DB::table('products')->where('status', '<>', 'draft')->exists()) {
            throw new RuntimeException('Products are active or discontinued; this rollback would lose their state, since before it a Product could only be a draft. Nothing was rolled back.');
        }

        foreach (self::SEARCHED as $column) {
            DB::statement("DROP INDEX IF EXISTS products_{$column}_trgm");
        }

        // The extension stays: dropping it could take other objects with it.
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_live_check');
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_quarantine_check');
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_status_check');
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_status_check CHECK (status IN ('draft'))");
        DB::statement('ALTER TABLE products DROP COLUMN quarantine_reason');
        DB::statement('ALTER TABLE products DROP COLUMN quarantined');
    }
};
