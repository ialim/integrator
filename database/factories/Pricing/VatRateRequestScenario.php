<?php

namespace Database\Factories\Pricing;

use App\Modules\Pricing\Actions\RequestVatRateChange;
use App\Modules\Pricing\Approvals\VatRateChange;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Queries\PendingApprovals;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\FirstAdminFactory;

/**
 * A VAT rate change to 10% waiting for a second person, asked now by the
 * founder's Admin, who is created first when there is none. Adds nothing
 * when one waits. Test values only.
 */
final class VatRateRequestScenario
{
    public const RATE = '10';

    public const REASON = 'The new Finance Act raises VAT';

    public function __invoke(): void
    {
        ActionFactory::assertAvailable();
        $admin = StaffMember::query()->where('is_founder', true)->first() ?? FirstAdminFactory::new()->create();

        if (app(PendingApprovals::class)->waitingAbout(VatRateChange::KIND, app(PricingRules::class)->vatRate()->id) === null) {
            app(RequestVatRateChange::class)->handle($admin, self::RATE, self::REASON);
        }
    }
}
