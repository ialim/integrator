<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\PlatformRateReconfirmation;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Finance or an Admin confirms that the Platform Rate in force still holds
 * (FR-20), once each Lagos day, with one press. It keeps the rate's source
 * and spread and asks for no reason. Setting a rate already counts for the
 * day, so either one refuses a second, saying who and when.
 */
#[NeedsCapability(PricingCapabilities::SET_RATE)]
final class ReconfirmPlatformRate extends PlatformRateAction
{
    public const AUDIT_ACTION = 'pricing.platform_rate_reconfirmed';

    /**
     * @param  string|null  $seenVersionId  the version the person was shown, so nobody confirms a rate they have not seen
     *
     * @throws RateChangeRefused when no rate is set, it is confirmed for today, or it is not the version shown
     * @throws AuthorizationException when $actor does not hold the capability
     */
    public function handle(Model $actor, ?string $seenVersionId): PlatformRateInForce
    {
        return $this->transaction(function () use ($actor, $seenVersionId): PlatformRateInForce {
            $current = $this->lockActor($actor);
            $row = $this->lockRate();
            $inForce = $this->rates->inForce() ?? throw new RateChangeRefused(RateRefusal::NoRateYet, 'Nothing was recorded: no rate is set yet. Set the first rate.');

            if ($inForce->isConfirmedToday) {
                throw new RateChangeRefused(RateRefusal::AlreadyConfirmedToday, "Nothing more was recorded: {$inForce->confirmedTodayWords()}");
            }

            if ($seenVersionId !== $inForce->versionId) {
                throw new RateChangeRefused(RateRefusal::RateChangedSince, "Nothing was recorded: the rate changed after you opened this page. It is now {$inForce->words()}. Check it, then reconfirm it.");
            }

            $now = $this->clock->now();
            (new PlatformRateReconfirmation)->forceFill([
                'version_id' => $inForce->versionId,
                'lagos_day' => PlatformRates::lagosDay($now),
                'reconfirmed_by' => (string) $current->getKey(),
                'reconfirmed_at' => $now,
            ])->save();
            $this->audit(Actor::staff((string) $current->getKey()), self::AUDIT_ACTION, $row, [
                'rate' => Naira::plain($inForce->kobo()),
                'source' => $inForce->source,
                'spread' => Naira::plain(Naira::kobo($inForce->spread)),
            ]);

            return $this->rates->inForce() ?? throw new LogicException('The Platform Rate just reconfirmed is not in force.');
        });
    }
}
