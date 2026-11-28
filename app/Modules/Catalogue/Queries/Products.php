<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Actions\ProductAction;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\Models\RangeCompliance;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierCost;
use App\Modules\Catalogue\StatusTables\ProductRangeStatus;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Pricing\Queries\PricingRules;

/**
 * Reads Products for the console and for other modules: the list, one
 * Product with its Supplier Costs, the Platform Markup it takes from its
 * range (Pricing's) and its Active Supplier (Admin's), both read-only; and
 * how many Products a range holds or a Supplier has a cost for. Read-only.
 * Staff-only: Supplier Costs and Supplier names never reach an Integrator
 * surface or API.
 */
final class Products
{
    /** The audit trail's subject type for a Product. */
    public const AUDIT_SUBJECT = 'products';

    /** The audit trail's subject type for a Supplier Cost. */
    public const COST_AUDIT_SUBJECT = 'supplier_costs';

    public function __construct(private readonly PricingRules $pricing) {}

    /**
     * Every Product, by SKU.
     *
     * @return list<ProductRow>
     */
    public function list(): array
    {
        $ranges = ProductRange::query()->pluck('name', 'id')->all();
        $suppliers = self::supplierNames();

        return Product::query()
            ->orderByRaw('upper(sku)')
            ->orderBy('id')
            ->get()
            ->map(fn (Product $product): ProductRow => new ProductRow(
                $product->id,
                $product->sku,
                $product->name,
                (string) ($ranges[$product->product_range_id] ?? ''),
                $product->status->label(),
                $product->active_supplier_id === null ? null : ($suppliers[$product->active_supplier_id] ?? null),
            ))
            ->values()
            ->all();
    }

    public function find(string $id): ?ProductRecord
    {
        $product = Product::query()->find($id);

        return $product instanceof Product ? $this->record($product) : null;
    }

    /** How many Products the range holds, whatever their state. */
    public function countInRange(string $rangeId): int
    {
        return Product::query()->where('product_range_id', $rangeId)->count();
    }

    /** How many Products the Supplier has a Supplier Cost for. */
    public function countForSupplier(string $supplierId): int
    {
        return SupplierCost::query()->where('supplier_id', $supplierId)->distinct()->count('product_id');
    }

    /** How many drafts there are. */
    public function draftCount(): int
    {
        return Product::query()->where('status', ProductStatus::Draft->value)->count();
    }

    /**
     * The ranges a Product can be added to, id => name, by name.
     *
     * @return array<string, string>
     */
    public function activeRanges(): array
    {
        return ProductRange::query()
            ->where('status', ProductRangeStatus::Active->value)
            ->orderByRaw('lower(name)')
            ->pluck('name', 'id')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();
    }

    /**
     * The compliance each range needs, range id => value.
     *
     * @return array<string, string>
     */
    public function rangeCompliance(): array
    {
        return ProductRange::query()
            ->get()
            ->mapWithKeys(fn (ProductRange $range): array => [$range->id => $range->compliance->value])
            ->all();
    }

    /**
     * The Suppliers a cost can be from: every recorded one, id => legal name, by name.
     *
     * @return array<string, string>
     */
    public function suppliers(): array
    {
        return Supplier::query()
            ->orderByRaw('lower(legal_name)')
            ->pluck('legal_name', 'id')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();
    }

    /**
     * The units a Product is sold in, value => words.
     *
     * @return array<string, string>
     */
    public static function units(): array
    {
        return ProductAction::UNITS;
    }

    /**
     * The details staff record, in the order the form asks for them.
     *
     * @return list<string>
     */
    public static function detailFields(): array
    {
        return array_keys(ProductAction::DETAILS);
    }

    private function record(Product $product): ProductRecord
    {
        $range = ProductRange::query()->findOrFail($product->product_range_id);
        $suppliers = self::supplierNames();
        $details = [];

        foreach (self::detailFields() as $field) {
            $details[$field] = $product->getAttribute($field);
        }

        $costs = SupplierCost::query()
            ->where('product_id', $product->id)
            ->get()
            ->map(fn (SupplierCost $cost): SupplierCostRow => new SupplierCostRow(
                $cost->id,
                $cost->supplier_id,
                (string) ($suppliers[$cost->supplier_id] ?? ''),
                (string) $cost->cost_usd,
                $cost->set_on,
                $cost->supplier_id === $product->active_supplier_id,
            ))
            ->sortBy(fn (SupplierCostRow $cost): string => mb_strtolower($cost->supplierName))
            ->values()
            ->all();

        return new ProductRecord(
            $product->id,
            $product->sku,
            $product->name,
            $details,
            $product->status->value,
            $product->status->label(),
            $range->id,
            $range->name,
            $range->compliance !== RangeCompliance::None,
            $range->compliance->label(),
            $this->pricing->markupFor($range->id)?->words(),
            $product->active_supplier_id === null ? null : ($suppliers[$product->active_supplier_id] ?? null),
            $costs,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function supplierNames(): array
    {
        return Supplier::query()->pluck('legal_name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
    }
}
