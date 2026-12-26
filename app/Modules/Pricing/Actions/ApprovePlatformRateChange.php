<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\PlatformRateRequest;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\RecordApproval;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Another Finance member or an Admin approves a Platform Rate change that
 * waits for them (FR-20, AD-23). The only place such a change takes effect:
 * a new version, in force at once, set by whoever asked and approved by
 * $actor. It counts as the day's reconfirmation and takes the place of the
 * rate the day began with.
 *
 * Everything is checked again under locks. The person asking is locked with
 * the person deciding, because the new version names both: otherwise it could
 * wait for whoever asked while they wait for the request.
 */
#[NeedsCapability(PricingCapabilities::APPROVE_RATE)]
final class ApprovePlatformRateChange extends PlatformRateAction
{
    public const AUDIT_ACTION = 'pricing.platform_rate_approved';

    public function __construct(
        Clock $clock,
        PlatformRates $rates,
        private readonly PendingApprovals $approvals,
        private readonly RecordApproval $record,
    ) {
        parent::__construct($clock, $rates);
    }

    /**
     * @throws TransitionRefused when it is already closed, has lapsed, or is $actor's own
     * @throws ChangeNoLongerApplies when the rate moved on, or the change is not one a second person decides
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when no such request exists
     */
    public function handle(Model $actor, string $approvalId, string $note = ''): PlatformRateInForce
    {
        return $this->transaction(function () use ($actor, $approvalId, $note): PlatformRateInForce {
            // Who asked never changes, so it can be read before the locks.
            $askedBy = $this->approvals->find($approvalId)?->requestedBy;
            $current = $this->lockActor($actor, ...($askedBy === null ? [] : [$askedBy]));
            $row = $this->lockRate();
            app(LockPendingApproval::class)->handle($approvalId);

            $approval = $this->record->handle($current, PlatformRateChange::KIND, $approvalId, $note);
            $request = PlatformRateRequest::query()->findOrFail($approval->changeId);
            $inForce = $this->rates->inForce();

            if ($inForce === null || $inForce->versionId !== $request->against_version_id) {
                throw new ChangeNoLongerApplies('Nothing was changed: the rate is no longer the one this was asked against. Decline it, and it can be asked again.');
            }

            $to = Naira::kobo($request->rate);
            $check = $this->check($inForce, $to);

            if (! $check->needsSecondPerson()) {
                throw new ChangeNoLongerApplies("Nothing was changed: {$check->words()} That is not a change a second person decides.");
            }

            return $this->putInForce($current, $row, $inForce, [
                'rate' => $to,
                'source' => $request->source,
                'spread' => Naira::kobo($request->spread),
                'reason' => $approval->reason,
            ], isOverride: false, auditAction: self::AUDIT_ACTION, askedBy: $approval->requestedBy);
        });
    }
}
