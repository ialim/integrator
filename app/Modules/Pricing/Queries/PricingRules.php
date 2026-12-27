<?php

namespace App\Modules\Pricing\Queries;

use App\Modules\Pricing\Models\PricingSetting;
use App\Modules\Pricing\Models\RangeMarkup;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Reads the rules Admin sets in Pricing: each Product Range's Platform
 * Markup, the margin floor and the VAT rate. Read-only.
 */
final class PricingRules
{
    /**
     * Every range's markup, by range id.
     *
     * @return array<string, RulePercent>
     */
    public function markups(): array
    {
        $markups = [];

        foreach (RangeMarkup::query()->get() as $markup) {
            $markups[$markup->product_range_id] = $this->markup($markup);
        }

        return $markups;
    }

    public function markupFor(string $rangeId): ?RulePercent
    {
        $markup = RangeMarkup::query()->where('product_range_id', $rangeId)->first();

        return $markup instanceof RangeMarkup ? $this->markup($markup) : null;
    }

    /** The margin floor: the pre-VAT price is never below Supplier Cost × (1 + floor). */
    public function marginFloor(): RulePercent
    {
        return self::percentOf($this->setting(PricingSetting::MARGIN_FLOOR));
    }

    /** The VAT rate, included in every Selling Price. */
    public function vatRate(): RulePercent
    {
        return self::percentOf($this->setting(PricingSetting::VAT_RATE));
    }

    /** When the VAT rate was last changed; null while it is still the one it started at. */
    public function vatRateChangedAt(): ?CarbonImmutable
    {
        $setting = $this->setting(PricingSetting::VAT_RATE);

        return $setting->updated_at->equalTo($setting->created_at) ? null : $setting->updated_at;
    }

    private function setting(string $key): PricingSetting
    {
        return PricingSetting::query()->where('key', $key)->first()
            ?? throw new LogicException("The {$key} row is missing from pricing_settings; a migration inserts it.");
    }

    private static function percentOf(PricingSetting $setting): RulePercent
    {
        return new RulePercent($setting->id, $setting->getTable(), $setting->percent);
    }

    private function markup(RangeMarkup $markup): RulePercent
    {
        return new RulePercent($markup->id, $markup->getTable(), (string) $markup->markup_percent);
    }
}
