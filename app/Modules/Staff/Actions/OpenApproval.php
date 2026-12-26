<?php

namespace App\Modules\Staff\Actions;

use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Staff\Locks\LockStaffMember;
use App\Modules\Staff\Models\PendingApproval;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\StatusTables\ApprovalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Makes a change wait for a second person (AD-23). A nested Action: a
 * module's Request Action has checked the change, saved what was asked as
 * its own record, and holds the locks on the person asking, on the record
 * the change is about, and on any request already waiting about it
 * (`LockPendingApproval::waitingAbout()`). One that is past its expiry
 * lapses here; the Request Action has refused when one still waits, and a
 * unique index holds that.
 */
#[NeedsNoCapability('Nested inside a module\'s Request Action, which has already checked who may ask')]
final class OpenApproval extends ApprovalAction
{
    /**
     * @param  string  $aboutId  the record the change is about: one change of a kind waits about it at a time
     * @param  string  $changeId  the module's own record of what was asked
     */
    public function handle(Model $actor, string $kind, string $aboutId, string $changeId, string $reason, CarbonImmutable $expiresAt): Approval
    {
        return $this->transaction(function () use ($actor, $kind, $aboutId, $changeId, $reason, $expiresAt): Approval {
            $askedBy = (string) $actor->getKey();
            $this->assertLocked(LockStaffMember::ROOT, $askedBy);
            $this->lapseWaiting($kind, $aboutId, null, null);

            $approval = new PendingApproval;
            $approval->forceFill([
                'kind' => $kind,
                'about_id' => $aboutId,
                'change_id' => $changeId,
                'requested_by' => $askedBy,
                'requested_at' => $this->clock->now(),
                'reason' => $reason,
                'expires_at' => $expiresAt,
                'status' => ApprovalStatus::Waiting,
            ])->save();
            $read = $this->read($approval);
            $this->audit(Actor::staff($askedBy), 'approvals.change_requested', $approval, [
                'change' => $this->changes->of($kind)->describe($changeId)->title,
                'reason' => $reason,
                'lapses' => $read->lapsesWhen(),
            ]);

            return $read;
        });
    }
}
