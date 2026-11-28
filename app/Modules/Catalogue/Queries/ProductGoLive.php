<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Actions\SupplierAction;
use App\Modules\Catalogue\Actions\UsdAmount;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\Models\RangeCompliance;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierCost;

/**
 * Reads a Product against "Before it can go live" (FR-12, FR-14): each line
 * Clear or Needs action, in words, in this order:
 *
 * - a Product Range;
 * - a serialised answer;
 * - a Warranty Period, or None;
 * - all four returnability answers;
 * - a compliance reference, only where the range's compliance flag is not None;
 * - an Active Supplier with a Supplier Cost above zero.
 *
 * Documentation is never a line. "Make it active" re-reads these lines under
 * the Product's lock, and an edit to an active Product is refused when it
 * would leave a line at Needs action. Read-only.
 */
final class ProductGoLive
{
    public const RANGE = 'range';

    public const SERIALISED = 'serialised';

    public const WARRANTY = 'warranty';

    public const RETURNABILITY = 'returnability';

    public const COMPLIANCE = 'compliance';

    public const ACTIVE_SUPPLIER = 'active_supplier';

    /** Each line's name in words, in order. */
    public const LABELS = [
        self::RANGE => 'A Product Range',
        self::SERIALISED => 'A serialised answer',
        self::WARRANTY => 'A Warranty Period or None',
        self::RETURNABILITY => 'All four returnability answers',
        self::COMPLIANCE => 'A compliance reference',
        self::ACTIVE_SUPPLIER => 'An Active Supplier with a Supplier Cost above zero',
    ];

    /** What an active Product may not lose, per line, in words. */
    private const NEEDED = [
        self::RANGE => 'An active Product needs its Product Range.',
        self::SERIALISED => 'An active Product needs its serialised answer.',
        self::WARRANTY => 'An active Product needs its Warranty Period.',
        self::RETURNABILITY => 'An active Product needs all four returnability answers.',
        self::COMPLIANCE => 'An active Product needs its compliance reference.',
        self::ACTIVE_SUPPLIER => 'An active Product needs an Active Supplier with a Supplier Cost above zero.',
    ];

    /** The four returnability answers, field => words. */
    private const RETURNABILITY_FIELDS = [
        'is_special_order' => 'special order',
        'is_end_of_life' => 'end-of-life',
        'is_refurbished_or_demo' => 'refurbished or demonstration',
        'is_software_or_licence' => 'software or licence',
    ];

    /**
     * The lines for the Product as saved, or null when there is no such Product.
     *
     * @return ?list<GoLiveLine>
     */
    public function for(string $productId): ?array
    {
        $product = Product::query()->find($productId);

        if (! $product instanceof Product) {
            return null;
        }

        $range = ProductRange::query()->find($product->product_range_id);
        $cost = $product->active_supplier_id === null ? null : SupplierCost::query()
            ->where('product_id', $product->id)
            ->where('supplier_id', $product->active_supplier_id)
            ->value('cost_usd');
        $supplier = $product->active_supplier_id === null ? null : Supplier::query()->whereKey($product->active_supplier_id)->value('legal_name');

        return self::evaluate($product, $range, $supplier === null ? null : (string) $supplier, $cost === null ? null : (string) $cost);
    }

    /**
     * The lines for $product as it stands in memory, saved or not.
     *
     * @param  ?string  $supplierName  the Active Supplier's legal name, when it has one
     * @param  ?string  $activeCost  the Active Supplier's cost for it, as stored, when there is one
     * @return list<GoLiveLine>
     */
    public static function evaluate(Product $product, ?ProductRange $range, ?string $supplierName, ?string $activeCost): array
    {
        $lines = [
            self::line(self::RANGE, $range !== null, $range === null ? 'Needs action: choose one' : "Clear · {$range->name}", ['product_range_id']),
            self::line(self::SERIALISED, $product->is_serialised !== null, match ($product->is_serialised) {
                true => 'Clear · Serialised',
                false => 'Clear · Not serialised',
                null => 'Needs action: not answered',
            }, ['is_serialised']),
            self::warranty($product),
            self::returnability($product),
        ];

        if ($range !== null && $range->compliance !== RangeCompliance::None) {
            $reference = $product->compliance_reference;
            $stated = $reference !== null && SupplierAction::trimmed($reference) !== '';
            $lines[] = self::line(
                self::COMPLIANCE,
                $stated,
                $stated ? "Clear · {$reference}" : "Needs action: {$range->name} needs its {$range->compliance->label()} reference",
                ['compliance_reference'],
            );
        }

        $lines[] = self::activeSupplier($product, $supplierName, $activeCost);

        return $lines;
    }

    /**
     * The lines that need action, by name: "a Warranty Period or None and an Active Supplier …".
     *
     * @param  list<GoLiveLine>  $lines
     */
    public static function namesNeedingAction(array $lines): string
    {
        $names = array_map(fn (GoLiveLine $line): string => lcfirst($line->label), self::needingAction($lines));

        return match (count($names)) {
            0 => '',
            1 => $names[0],
            default => implode(', ', array_slice($names, 0, -1)).' and '.$names[count($names) - 1],
        };
    }

    /**
     * @param  list<GoLiveLine>  $lines
     * @return list<GoLiveLine>
     */
    public static function needingAction(array $lines): array
    {
        return array_values(array_filter($lines, fn (GoLiveLine $line): bool => ! $line->clear));
    }

    /**
     * "Nothing was changed: 2 lines need action: …" or "Off because 2 lines need action: …".
     *
     * @param  list<GoLiveLine>  $lines
     */
    public static function linesNeedAction(array $lines): string
    {
        $count = count(self::needingAction($lines));

        return $count.($count === 1 ? ' line needs' : ' lines need').' action: '.self::namesNeedingAction($lines);
    }

    /**
     * @param  list<string>  $missing
     */
    private static function line(string $key, bool $clear, string $detail, array $missing): GoLiveLine
    {
        return new GoLiveLine($key, self::LABELS[$key], $clear, $detail, $clear ? [] : $missing, self::NEEDED[$key]);
    }

    private static function warranty(Product $product): GoLiveLine
    {
        return match (true) {
            $product->warranty_none => self::line(self::WARRANTY, true, 'Clear · None', []),
            $product->warranty_months !== null => self::line(self::WARRANTY, true, 'Clear · '.$product->warranty_months.($product->warranty_months === 1 ? ' month' : ' months'), []),
            default => self::line(self::WARRANTY, false, 'Needs action: not given', ['warranty_months']),
        };
    }

    private static function returnability(Product $product): GoLiveLine
    {
        $missing = [];

        foreach (self::RETURNABILITY_FIELDS as $field => $words) {
            if ($product->getAttribute($field) === null) {
                $missing[$field] = $words;
            }
        }

        return match (count($missing)) {
            0 => self::line(self::RETURNABILITY, true, 'Clear', []),
            4 => self::line(self::RETURNABILITY, false, 'Needs action: not answered', array_keys($missing)),
            default => self::line(self::RETURNABILITY, false, 'Needs action: missing '.implode(', ', $missing), array_keys($missing)),
        };
    }

    private static function activeSupplier(Product $product, ?string $supplierName, ?string $activeCost): GoLiveLine
    {
        if ($product->active_supplier_id === null) {
            return self::line(self::ACTIVE_SUPPLIER, false, 'Needs action: none chosen yet. An Admin chooses it.', ['active_supplier_id']);
        }

        $name = $supplierName ?? 'the Active Supplier';

        if ($activeCost === null || preg_match('/[1-9]/', $activeCost) !== 1) {
            return self::line(self::ACTIVE_SUPPLIER, false, "Needs action: no Supplier Cost from {$name}", ['active_supplier_id']);
        }

        return self::line(self::ACTIVE_SUPPLIER, true, "Clear · {$name}, ".UsdAmount::words($activeCost), []);
    }
}
