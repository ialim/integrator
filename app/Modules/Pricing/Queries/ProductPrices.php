<?php

namespace App\Modules\Pricing\Queries;

/**
 * Prices Products from what is in force when it is asked (FR-19): a new
 * Platform Rate, markup, margin floor or VAT rate changes every price at
 * once, with nothing recomputed or stored. Read-only.
 */
final class ProductPrices
{
    public function __construct(private readonly PricingRules $rules, private readonly PlatformRates $rates) {}

    /**
     * What is in force now, for pricing many Products. Four separate reads,
     * not one moment: whoever keeps a price (Story 2.11) must call this under
     * the rules' and the rate's locks, or inside one database snapshot.
     */
    public function inForce(): PriceBasis
    {
        return new PriceBasis(
            array_map(fn (RulePercent $markup): string => $markup->percent, $this->rules->markups()),
            $this->rules->marginFloor()->percent,
            $this->rules->vatRate()->percent,
            $this->rates->figureInForce(),
        );
    }

    /**
     * One Product's price now, or what is missing for it.
     *
     * @param  string|null  $costUsd  its Active Supplier's cost, as stored
     */
    public function price(string $rangeId, bool $hasActiveSupplier, ?string $costUsd): ProductPrice
    {
        return $this->inForce()->price($rangeId, $hasActiveSupplier, $costUsd);
    }
}
