<?php

namespace Database\Factories\Pricing;

use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\FrozenClock;
use App\Modules\Staff\Models\StaffMember;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\ActiveFinanceScenario;
use Database\Factories\Staff\FirstAdminFactory;

/**
 * A Platform Rate with a short history, through the rate Actions: the first
 * rate three days ago, a small change the day after, and yesterday's
 * reconfirmation, so today's is still to do. Set by the Finance member when
 * there is one, otherwise by the founder's Admin, who is created first when
 * there is none. Adds nothing when a rate is set. Test values only.
 */
final class PlatformRateScenario
{
    public const FIRST = '1,350.00';

    public const IN_FORCE = '1,368.00';

    public function __invoke(): void
    {
        ActionFactory::assertAvailable();

        if (app(PlatformRates::class)->inForce() !== null) {
            return;
        }

        $actor = StaffMember::query()->where('email', ActiveFinanceScenario::EMAIL)->first()
            ?? StaffMember::query()->where('is_founder', true)->first()
            ?? FirstAdminFactory::new()->create();

        $this->fromThePast(app(Clock::class), $actor);
    }

    /** Borrows the Clock for the three days before now, then gives $clock back. */
    private function fromThePast(Clock $clock, StaffMember $actor): void
    {
        $now = $clock->now();
        $wasFrozen = $clock instanceof FrozenClock && $clock->isFrozen();
        $past = new FrozenClock;
        app()->instance(Clock::class, $past);

        try {
            $past->set($now->subDays(3));
            PlatformRateFactory::new()->create(['actor' => $actor, 'rate' => self::FIRST, 'reason' => 'The first rate']);
            $past->set($now->subDays(2));
            $rate = PlatformRateFactory::new()->create(['actor' => $actor, 'rate' => self::IN_FORCE, 'reason' => 'The bank moved after the morning announcement']);
            $past->set($now->subDay());
            app(ReconfirmPlatformRate::class)->handle($actor, $rate->versionId);
        } finally {
            $past->reset();
            app()->instance(Clock::class, $clock);

            // Resetting the borrowed clock also let Carbon's test time go.
            if ($wasFrozen) {
                $clock->set($now);
            }
        }
    }
}
