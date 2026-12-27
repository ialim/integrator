<?php

namespace App\Modules\Pricing\Providers;

use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Approvals\VatRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Filament\PlatformRatePage;
use App\Modules\Pricing\Filament\PricingAndRules;
use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\Capabilities\CapabilityDeclarations;
use App\Modules\Shared\Filament\ConsoleRail;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;

final class PricingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(CapabilityDeclarations::class, function (CapabilityDeclarations $declarations): void {
            PricingCapabilities::declareIn($declarations);
        });

        // A Platform Rate change above 3% and every VAT rate change wait on Staff's Approvals page (AD-23).
        $this->callAfterResolving(TwoPersonChanges::class, function (TwoPersonChanges $changes): void {
            $changes->declare(PlatformRateChange::KIND, PlatformRateChange::class);
            $changes->declare(VatRateChange::KIND, VatRateChange::class);
        });

        // The Pricing and rules and the Platform Rate pages join the staff console only; Filament appends it to Staff's own pages.
        Panel::configureUsing(function (Panel $panel): void {
            if ($panel->getId() === ConsoleRail::PANEL) {
                $panel->pages([PricingAndRules::class, PlatformRatePage::class]);
            }
        });
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../Filament/views', 'pricing');
    }
}
