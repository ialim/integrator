<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Actions\SetSupplierCost;
use App\Modules\Catalogue\Queries\ProductRanges;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Staff\Models\StaffMember;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\FirstAdminFactory;
use LogicException;

/**
 * Two draft Products, through the Catalogue Actions by the founder's Admin:
 * CAM-0415 in IP cameras with gaps (only its identity is given, and the
 * range needs a compliance reference), and NVR-0208 in Recorders with every
 * field answered and two Supplier Costs, so the Products pages have both to
 * check. Adds the two ranges and the three Suppliers first when they are
 * missing; adds nothing when the Products are already there. Test values
 * only.
 */
final class ProductsScenario
{
    public const WITH_GAPS = 'CAM-0415';

    public const COMPLETE = 'NVR-0208';

    public function __invoke(): void
    {
        ActionFactory::assertAvailable();
        (new ProductRangesScenario)();
        (new SuppliersScenario)();

        $admin = StaffMember::query()->where('is_founder', true)->first() ?? FirstAdminFactory::new()->create();
        $existing = array_map(fn ($product) => strtoupper($product->sku), app(Products::class)->list());
        $ranges = [];

        foreach (app(ProductRanges::class)->all() as $range) {
            $ranges[$range->name] = $range->id;
        }

        $suppliers = [];

        foreach (app(Suppliers::class)->list() as $supplier) {
            $suppliers[$supplier->legalName] = $supplier->id;
        }

        $range = fn (string $name): string => $ranges[$name] ?? throw new LogicException("The {$name} range is missing.");

        if (! in_array(self::WITH_GAPS, $existing, true)) {
            ProductFactory::new()->create(['actor' => $admin, 'details' => [
                'sku' => self::WITH_GAPS,
                'name' => '8MP PoE bullet camera',
                'brand' => 'Northgate',
                'model' => 'BL8P',
                'product_range_id' => $range('IP cameras'),
            ]]);
        }

        if (! in_array(self::COMPLETE, $existing, true)) {
            $product = ProductFactory::new()->create(['actor' => $admin, 'details' => [
                ...ProductFactory::COMPLETE,
                'product_range_id' => $range('Recorders'),
            ]]);
            app(SetSupplierCost::class)->handle($admin, $product->id, $suppliers[SuppliersScenario::APPROVED], '96.50');
            app(SetSupplierCost::class)->handle($admin, $product->id, $suppliers[SuppliersScenario::APPROVED_WITH_REASON], '99.00');
        }
    }
}
