<?php

namespace Database\Factories\Pricing;

use App\Modules\Pricing\Actions\RequestPlatformRateChange;
use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Queries\PendingApprovals;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\ActiveFinanceScenario;

/**
 * A Platform Rate change of 3.4% waiting for a second person, asked now by
 * the Finance member when there is one, otherwise by the founder's Admin.
 * Sets the rate first when there is none. Adds nothing when one waits. Test
 * values only.
 */
final class PlatformRateRequestScenario
{
    public const RATE = '1,414.50';

    public function __invoke(): void
    {
        ActionFactory::assertAvailable();
        app(PlatformRateScenario::class)();

        $rates = app(PlatformRates::class);

        if (app(PendingApprovals::class)->waitingAbout(PlatformRateChange::KIND, $rates->id()) !== null) {
            return;
        }

        $actor = StaffMember::query()->where('email', ActiveFinanceScenario::EMAIL)->first()
            ?? StaffMember::query()->where('is_founder', true)->firstOrFail();

        app(RequestPlatformRateChange::class)->handle(
            $actor,
            self::RATE,
            "Our bank's dollar rate at 10:45 am",
            '6.00',
            'The bank moved after the 10:30 am announcement',
            (string) $rates->inForce()?->versionId,
        );
    }
}
