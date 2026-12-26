<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Shared\Capabilities\NeedsCapability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * An Admin sets a Platform Rate that was refused as a probable typing error,
 * above 10%, with a reason (FR-20). It is in force at once, marked and
 * audited as an override, and takes the place of the rate the day began with.
 * It is no way past the second person: a change within 10% is refused here.
 */
#[NeedsCapability(PricingCapabilities::OVERRIDE_RATE)]
final class OverridePlatformRate extends PlatformRateAction
{
    public const AUDIT_ACTION = 'pricing.platform_rate_overridden';

    /**
     * @param  string  $seenVersionId  the version the refused change was judged against (RateCheck::$versionId), so nobody overrides a rate they never saw
     *
     * @throws InvalidRateDetails when a figure, the source or the reason is refused, or the rate is the one in force
     * @throws RateChangeRefused when there is no rate yet, it is no longer the one seen, or the change is within 10%
     * @throws AuthorizationException when $actor does not hold the capability
     */
    public function handle(Model $actor, string $rate, string $source, string $spread, string $reason, string $seenVersionId): PlatformRateInForce
    {
        return $this->transaction(function () use ($actor, $rate, $source, $spread, $reason, $seenVersionId): PlatformRateInForce {
            $current = $this->lockActor($actor);
            $row = $this->lockRate();
            $this->lockWaitingRequest($row);
            $details = $this->details($rate, $source, $spread, $reason);
            $inForce = $this->rates->inForce() ?? throw new RateChangeRefused(RateRefusal::NoRateYet, 'Nothing was changed: no rate is set yet, so there is nothing to override. Set the first rate.');

            if ($seenVersionId !== $inForce->versionId) {
                throw new RateChangeRefused(RateRefusal::RateChangedSince, "Nothing was changed: the rate changed while you were confirming the override. It is now {$inForce->words()}. Check it, then change the rate again.");
            }

            $check = $this->check($inForce, $details['rate']);

            if ($check->needsSecondPerson()) {
                throw new RateChangeRefused(RateRefusal::NeedsSecondPerson, "Nothing was changed: {$check->words()} Above ".RateCheck::SECOND_PERSON_ABOVE.'% a second person is needed, and an override does not replace them.', $check);
            }

            if (! $check->isProbableTypingError()) {
                throw new RateChangeRefused(RateRefusal::NoOverrideNeeded, "Nothing was changed: {$check->words()} That needs no override. Use “Change the rate”.", $check);
            }

            return $this->putInForce($current, $row, $inForce, $details, isOverride: true, auditAction: self::AUDIT_ACTION);
        });
    }
}
