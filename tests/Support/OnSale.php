<?php

namespace Tests\Support;

use App\Modules\Catalogue\Actions\AddSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Actions\CreateProduct;
use App\Modules\Catalogue\Actions\CreateProductRange;
use App\Modules\Catalogue\Actions\MakeProductActive;
use App\Modules\Catalogue\Actions\SetFirstActiveSupplier;
use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Queries\ProductRanges;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Staff\Models\StaffMember;
use Database\Factories\Catalogue\ProductFactory;
use Database\Factories\Catalogue\SupplierFactory;

/**
 * Products to price, made through the Catalogue Actions: all in one range,
 * "Recorders" at its starting 25% markup, bought from one approved Supplier.
 */
final class OnSale
{
    /** A Product on sale at $cost US dollars; returns its id. */
    public static function product(StaffMember $admin, string $sku, string $cost): string
    {
        $id = self::draft($admin, $sku);
        app(SetSupplierCost::class)->handle($admin, $id, self::supplier($admin), $cost);
        app(SetFirstActiveSupplier::class)->handle($admin, $id, self::supplier($admin));
        app(MakeProductActive::class)->handle($admin, $id);

        return $id;
    }

    /** A draft with every detail but a cost and an Active Supplier. */
    public static function draft(StaffMember $admin, string $sku): string
    {
        return app(CreateProduct::class)->handle($admin, [...ProductFactory::COMPLETE, 'sku' => $sku, 'name' => "Recorder {$sku}", 'model' => $sku, 'product_range_id' => self::range($admin)])->id;
    }

    public static function range(StaffMember $admin): string
    {
        return (app(ProductRanges::class)->all()[0] ?? app(CreateProductRange::class)->handle($admin, 'Recorders', 'none'))->id;
    }

    public static function supplier(StaffMember $admin): string
    {
        $supplier = app(Suppliers::class)->list()[0] ?? null;

        if ($supplier !== null) {
            return $supplier->id;
        }

        $id = app(AddSupplier::class)->handle($admin, SupplierFactory::COMPLETE)->id;
        app(ApproveSupplierWithReason::class)->handle($admin, $id, 'Its papers are on their way');

        return $id;
    }
}
