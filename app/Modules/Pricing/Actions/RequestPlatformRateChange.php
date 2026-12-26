<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\PlatformRateRequest;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Actions\OpenApproval;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * Finance or an Admin asks a second person for a Platform Rate change above
 * 3% and up to 10% (FR-20, AD-23). Nothing changes but the request: the rate
 * moves only inside {@see ApprovePlatformRateChange}. One request waits at a
 * time, until the end of the Lagos day it was asked on.
 */
#[NeedsCapability(PricingCapabilities::SET_RATE)]
final class RequestPlatformRateChange extends PlatformRateAction
{
    public function __construct(
        Clock $clock,
        PlatformRates $rates,
        private readonly PendingApprovals $approvals,
        private readonly OpenApproval $open,
        private readonly PlatformRateChange $change,
    ) {
        parent::__construct($clock, $rates);
    }

    /**
     * @param  string  $seenVersionId  the version the change was judged against (RateCheck::$versionId), so nobody asks about a rate they never saw
     *
     * @throws InvalidRateDetails when a figure, the source or the reason is refused, or the rate is the one in force
     * @throws RateChangeRefused when a request already waits, there is no rate yet, it is no longer the one seen, or the change is not one a second person decides
     * @throws AuthorizationException when $actor does not hold the capability
     */
    public function handle(Model $actor, string $rate, string $source, string $spread, string $reason, string $seenVersionId): Approval
    {
        return $this->transaction(function () use ($actor, $rate, $source, $spread, $reason, $seenVersionId): Approval {
            $current = $this->lockActor($actor);
            $row = $this->lockRate();
            $this->lockWaitingRequest($row);
            $details = $this->details($rate, $source, $spread, $reason);
            $waiting = $this->approvals->waitingAbout(PlatformRateChange::KIND, $row->id);

            if ($waiting !== null) {
                throw new RateChangeRefused(RateRefusal::RequestWaiting, $this->alreadyWaitingWords($waiting));
            }

            $inForce = $this->rates->inForce() ?? throw new RateChangeRefused(RateRefusal::NoRateYet, 'Nothing was asked: no rate is set yet. Set the first rate.');

            if ($seenVersionId !== $inForce->versionId) {
                throw new RateChangeRefused(RateRefusal::RateChangedSince, "Nothing was asked: the rate changed while you were confirming this. It is now {$inForce->words()}. Check it, then change the rate again.");
            }

            $check = $this->check($inForce, $details['rate']);
            $this->refuseTypingError($check);

            if (! $check->needsSecondPerson()) {
                throw new RateChangeRefused(RateRefusal::NoSecondPersonNeeded, "Nothing was asked: {$check->words()} That needs no second person. Use “Change the rate”.", $check);
            }

            $request = new PlatformRateRequest;
            $request->forceFill([
                'against_version_id' => $inForce->versionId,
                'rate' => Naira::stored($details['rate']),
                'source' => $details['source'],
                'spread' => Naira::stored($details['spread']),
                'why_two' => $check->words(),
            ])->save();

            return $this->open->handle($current, PlatformRateChange::KIND, $row->id, $request->id, $details['reason'], PlatformRates::endOfDay($this->clock->now()));
        });
    }

    /** Why a second request is refused, naming the one that waits. */
    public function alreadyWaitingWords(Approval $waiting): string
    {
        $title = $this->change->describe($waiting->changeId)->title;

        return "Nothing was asked: {$waiting->requestedByName} already asked for a change {$waiting->askedWhen()}, and it still waits. {$title}. Only one rate change waits at a time.";
    }
}
