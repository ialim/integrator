<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\SupplierCost;
use App\Modules\Catalogue\StatusTables\ProductStatus;

/**
 * Reads the Products on sale, active and not quarantined, for Pricing. It
 * knows no price: {@see Products} reads those from Pricing. Read-only.
 */
final class ProductsOnSale
{
    /**
     * @return list<ProductOnSale> by SKU
     */
    public function all(): array
    {
        $products = Product::query()
            ->where('status', ProductStatus::Active->value)
            ->where('quarantined', false)
            ->orderByRaw('upper(sku)')
            ->get(['id', 'sku', 'name', 'product_range_id', 'active_supplier_id']);
        $costs = SupplierCost::query()
            ->join('products', 'products.id', '=', 'supplier_costs.product_id')
            ->where('products.status', ProductStatus::Active->value)
            ->where('products.quarantined', false)
            ->whereColumn('supplier_costs.supplier_id', 'products.active_supplier_id')
            ->pluck('supplier_costs.cost_usd', 'supplier_costs.product_id');

        return array_values($products->map(fn (Product $product): ProductOnSale => new ProductOnSale(
            $product->id,
            $product->sku,
            $product->name,
            $product->product_range_id,
            $product->active_supplier_id !== null,
            isset($costs[$product->id]) ? (string) $costs[$product->id] : null,
        ))->all());
    }
}
