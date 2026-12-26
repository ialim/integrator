<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Shared\Capabilities\NeedsCapability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * Finance or an Admin sets the Platform Rate (FR-20): naira to one US dollar,
 * with its source, spread and a reason. It is a new version, in force at
 * once, and counts as the day's reconfirmation. The rate typed is the final
 * one; the spread is only recorded.
 *
 * A change above 3%, on its own or on the day, is refused because it needs a
 * second person, and one above 10% as a probable typing error, for Finance
 * and Admin alike; {@see OverridePlatformRate} is an Admin's way past the
 * second. The first rate has nothing to compare with, so it is saved only
 * once the person has confirmed it, shown back in words.
 */
#[NeedsCapability(PricingCapabilities::SET_RATE)]
final class SetPlatformRate extends PlatformRateAction
{
    public const AUDIT_ACTION = 'pricing.platform_rate_set';

    /**
     * @param  bool  $firstRateConfirmed  that the person confirmed this rate shown back in words; only the first rate asks
     *
     * @throws InvalidRateDetails when a figure, the source or the reason is refused, or the rate is the one in force
     * @throws RateChangeRefused when a guard refuses the change
     * @throws AuthorizationException when $actor does not hold the capability
     */
    public function handle(Model $actor, string $rate, string $source, string $spread, string $reason, bool $firstRateConfirmed = false): PlatformRateInForce
    {
        return $this->transaction(function () use ($actor, $rate, $source, $spread, $reason, $firstRateConfirmed): PlatformRateInForce {
            $current = $this->lockActor($actor);
            $row = $this->lockRate();
            $details = $this->details($rate, $source, $spread, $reason);
            $inForce = $this->rates->inForce();

            if ($inForce === null && ! $firstRateConfirmed) {
                throw new RateChangeRefused(RateRefusal::FirstRateNotConfirmed, 'This is the first rate, so there is nothing to check it against. Confirm it before it is saved.');
            }

            if ($inForce !== null) {
                $check = $this->check($inForce, $details['rate']);

                if ($check->isProbableTypingError()) {
                    throw new RateChangeRefused(RateRefusal::ProbableTypingError, "Nothing was changed: {$check->words()} Above ".RateCheck::TYPING_ERROR_ABOVE.'% is refused as a probable typing error. If the figure is right, an Admin can override this with a reason.', $check);
                }

                if ($check->needsSecondPerson()) {
                    throw new RateChangeRefused(RateRefusal::NeedsSecondPerson, "Nothing was changed: {$check->words()} Above ".RateCheck::SECOND_PERSON_ABOVE.'% a second person is needed.', $check);
                }
            }

            return $this->putInForce($current, $row, $inForce, $details, isOverride: false, auditAction: self::AUDIT_ACTION);
        });
    }
}
