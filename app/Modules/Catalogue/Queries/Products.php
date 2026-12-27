<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Actions\ProductAction;
use App\Modules\Catalogue\Actions\UsdAmount;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\Models\RangeCompliance;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierCost;
use App\Modules\Catalogue\StatusTables\ProductRangeStatus;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Catalogue\StatusTables\SupplierStatus;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Pricing\Queries\ProductPrices;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Reads Products for the console and for other modules: the list, filtered
 * by its chips and searched with pg_trgm; one Product with its Supplier
 * Costs, its "Before it can go live" lines, the Platform Markup it takes
 * from its range (Pricing's) and its Active Supplier (Admin's), both
 * read-only, and its prices as Pricing works them out now; and how many Products a range holds or a Supplier has a cost
 * for. Read-only.
 * Staff-only: Supplier Costs and Supplier names never reach an Integrator
 * surface or API.
 */
final class Products
{
    /** The audit trail's subject type for a Product. */
    public const AUDIT_SUBJECT = 'products';

    /** The audit trail's subject type for a Supplier Cost. */
    public const COST_AUDIT_SUBJECT = 'supplier_costs';

    public const ALL = 'all';

    public const NEEDS_ATTENTION = 'needs_attention';

    public const DRAFTS = 'drafts';

    public const DISCONTINUED = 'discontinued';

    /** The list's filter chips, in order, with their words. "Needs attention" is a quarantined Product. */
    public const CHIPS = [
        self::ALL => 'All',
        self::NEEDS_ATTENTION => 'Needs attention',
        self::DRAFTS => 'Drafts',
        self::DISCONTINUED => 'Discontinued',
    ];

    /** The longest search the list reads; longer text is cut. */
    private const SEARCH_MAX = 120;

    /** How many edits away a SKU or model still counts as a near match. */
    private const NEAR = 2;

    public function __construct(private readonly PricingRules $pricing, private readonly ProductPrices $prices) {}

    /**
     * Every Product the chip lets through, by SKU; with a search, only those
     * whose SKU, name, brand or model match it (pg_trgm), an exact or near
     * SKU or model match first, then the closest.
     *
     * @return list<ProductRow>
     */
    public function list(string $chip = self::ALL, string $search = ''): array
    {
        if (! array_key_exists($chip, self::CHIPS)) {
            throw new LogicException("The Products list has no chip [{$chip}].");
        }

        $query = self::chipped(Product::query(), $chip)->orderByRaw('upper(sku)')->orderBy('id');
        $search = self::searchText($search);

        if ($search === '') {
            return $this->rows($query->get()->all());
        }

        $like = '%'.addcslashes($search, '%_\\').'%';
        $query->select('products.*')
            ->selectRaw("greatest(similarity(sku, ?), similarity(coalesce(model, ''), ?), word_similarity(?, name), word_similarity(?, coalesce(brand, ''))) as search_score", [$search, $search, $search, $search])
            ->where(fn (Builder $match) => $match
                ->whereRaw('sku ILIKE ?', [$like])
                ->orWhereRaw('name ILIKE ?', [$like])
                ->orWhereRaw('brand ILIKE ?', [$like])
                ->orWhereRaw('model ILIKE ?', [$like])
                ->orWhereRaw('sku % ?', [$search])
                ->orWhereRaw('model % ?', [$search])
                ->orWhereRaw('? <% name', [$search])
                ->orWhereRaw('? <% brand', [$search]));

        return $this->rows(self::ranked($query->get()->all(), $search));
    }

    /**
     * How many Products each chip lets through, whatever is searched.
     *
     * @return array<string, int> chip => count, in the chips' order
     */
    public function chipCounts(): array
    {
        $counts = [];

        foreach (array_keys(self::CHIPS) as $chip) {
            $counts[$chip] = self::chipped(Product::query(), $chip)->count();
        }

        return $counts;
    }

    /** The search as the list reads it: one line, trimmed, at most 120 characters. */
    public static function searchText(string $search): string
    {
        return mb_substr(ProductAction::cleanLine($search), 0, self::SEARCH_MAX);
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
        return $this->countIn(ProductStatus::Draft);
    }

    /** How many Products are in $status. */
    public function countIn(ProductStatus $status): int
    {
        return Product::query()->where('status', $status->value)->count();
    }

    /**
     * The Suppliers an Admin may make a Product's first Active Supplier:
     * approved, with a Supplier Cost above zero for it. id => "Northgate
     * Distribution Ltd · USD 55.00", by name.
     *
     * @return array<string, string>
     */
    public function activeSupplierChoices(string $productId): array
    {
        $choices = [];
        $rows = SupplierCost::query()
            ->join('suppliers', 'suppliers.id', '=', 'supplier_costs.supplier_id')
            ->where('supplier_costs.product_id', $productId)
            ->where('supplier_costs.cost_usd', '>', 0)
            ->where('suppliers.status', SupplierStatus::Approved->value)
            ->orderByRaw('lower(suppliers.legal_name)')
            ->get(['supplier_costs.supplier_id', 'supplier_costs.cost_usd', 'suppliers.legal_name']);

        foreach ($rows as $row) {
            $choices[$row->supplier_id] = $row->getAttribute('legal_name').' · '.UsdAmount::words($row->cost_usd);
        }

        return $choices;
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

        $activeCost = null;

        foreach ($costs as $cost) {
            if ($cost->isActive) {
                $activeCost = $cost->costUsd;
            }
        }

        $activeName = $product->active_supplier_id === null ? null : ($suppliers[$product->active_supplier_id] ?? null);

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
            $activeName,
            $costs,
            $product->active_supplier_id,
            $product->quarantined,
            $product->quarantine_reason,
            ProductGoLive::evaluate($product, $range, $activeName, $activeCost),
            $this->prices->price($range->id, $product->active_supplier_id !== null, $activeCost),
        );
    }

    /**
     * @param  list<Product>  $products
     * @return list<ProductRow>
     */
    private function rows(array $products): array
    {
        $ranges = ProductRange::query()->get()->keyBy('id')->all();
        $suppliers = self::supplierNames();
        $activeCosts = SupplierCost::query()
            ->join('products', 'products.id', '=', 'supplier_costs.product_id')
            ->whereColumn('supplier_costs.supplier_id', 'products.active_supplier_id')
            ->pluck('supplier_costs.cost_usd', 'supplier_costs.product_id')
            ->map(fn (mixed $cost): string => (string) $cost)
            ->all();

        return array_map(function (Product $product) use ($ranges, $suppliers, $activeCosts): ProductRow {
            $supplier = $product->active_supplier_id === null ? null : ($suppliers[$product->active_supplier_id] ?? null);
            $progress = null;

            if ($product->status === ProductStatus::Draft) {
                $lines = ProductGoLive::evaluate($product, $ranges[$product->product_range_id] ?? null, $supplier, $activeCosts[$product->id] ?? null);
                $progress = (count($lines) - count(ProductGoLive::needingAction($lines))).' of '.count($lines).' clear';
            }

            return new ProductRow(
                $product->id,
                $product->sku,
                $product->name,
                $product->brand,
                $product->model,
                $product->status->value,
                $product->status->label(),
                $product->quarantined,
                $supplier,
                $progress,
            );
        }, $products);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private static function chipped(Builder $query, string $chip): Builder
    {
        return match ($chip) {
            self::NEEDS_ATTENTION => $query->where('quarantined', true),
            self::DRAFTS => $query->where('status', ProductStatus::Draft->value),
            self::DISCONTINUED => $query->where('status', ProductStatus::Discontinued->value),
            default => $query,
        };
    }

    /**
     * The matches in order: an exact SKU or model first, then a near one (the
     * fewest edits away), then the closest by trigram, then by SKU.
     *
     * @param  list<Product>  $products
     * @return list<Product>
     */
    private static function ranked(array $products, string $search): array
    {
        $typed = mb_strtoupper($search);
        $keyed = array_map(function (Product $product) use ($typed): array {
            $codes = [mb_strtoupper($product->sku)];

            if ($product->model !== null) {
                $codes[] = mb_strtoupper($product->model);
            }

            $distance = min(array_map(fn (string $code): int => levenshtein($typed, $code), $codes));

            return [
                'product' => $product,
                'order' => [
                    in_array($typed, $codes, true) ? 0 : 1,
                    $distance <= self::NEAR ? $distance : self::NEAR + 1,
                    -(float) $product->getAttribute('search_score'),
                    $codes[0],
                ],
            ];
        }, $products);

        usort($keyed, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(fn (array $row): Product => $row['product'], $keyed);
    }

    /**
     * @return array<string, string>
     */
    private static function supplierNames(): array
    {
        return Supplier::query()->pluck('legal_name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
    }
}
