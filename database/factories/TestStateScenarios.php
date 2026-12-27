<?php

namespace Database\Factories;

use Database\Factories\Catalogue\ProductRangesScenario;
use Database\Factories\Catalogue\ProductsScenario;
use Database\Factories\Catalogue\SupplierBankDetailsScenario;
use Database\Factories\Catalogue\SuppliersScenario;
use Database\Factories\Pricing\PlatformRateRequestScenario;
use Database\Factories\Pricing\PlatformRateScenario;
use Database\Factories\Pricing\VatRateRequestScenario;
use Database\Factories\Staff\ActiveFinanceScenario;
use Database\Factories\Staff\ActiveOperationsScenario;
use Database\Factories\Staff\FirstAdminScenario;
use Database\Factories\Staff\InvitedStaffScenario;

/**
 * The named states `php artisan app:seed-test-state` can create. Each entry is
 * an invokable class that builds its state only through {@see ActionFactory}
 * subclasses. Epics add scenarios as their Actions arrive (for example a
 * Level 3 business, an approved Supplier, an active Product with stock).
 */
final class TestStateScenarios
{
    /**
     * @return array<string, class-string> name => invokable scenario class
     */
    public static function all(): array
    {
        return [
            'first-admin' => FirstAdminScenario::class,
            'invited-staff' => InvitedStaffScenario::class,
            'active-operations' => ActiveOperationsScenario::class,
            'active-finance' => ActiveFinanceScenario::class,
            'product-ranges' => ProductRangesScenario::class,
            'suppliers' => SuppliersScenario::class,
            'products' => ProductsScenario::class,
            'platform-rate' => PlatformRateScenario::class,
            'rate-request' => PlatformRateRequestScenario::class,
            'supplier-bank-details' => SupplierBankDetailsScenario::class,
            'vat-request' => VatRateRequestScenario::class,
        ];
    }
}
