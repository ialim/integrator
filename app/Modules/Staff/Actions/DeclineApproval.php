<?php

namespace App\Modules\Staff\Actions;

use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Capabilities\StaffCapabilities;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Queries\Approval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * A second person declines a change of any kind, with a reason that goes to
 * whoever asked (AD-23). The change itself is never touched, so this needs
 * no module's own Action.
 */
#[NeedsCapability(StaffCapabilities::USE_APPROVALS)]
final class DeclineApproval extends ApprovalAction
{
    public const MOVE = 'decline';

    /**
     * @throws NoReasonToDecline
     * @throws NoteRefused when the reason holds words this kind does not allow to be kept
     * @throws TransitionRefused when it is already closed, has lapsed, or is $actor's own
     * @throws AuthorizationException when $actor may not decide this kind
     * @throws ModelNotFoundException when no such request exists
     */
    public function handle(Model $actor, string $approvalId, #[SensitiveParameter] string $reason): Approval
    {
        return $this->transaction(function () use ($actor, $approvalId, $reason): Approval {
            $current = $this->lockActor($actor);
            app(LockPendingApproval::class)->handle($approvalId);
            $approval = $this->stillWaiting($approvalId, self::MOVE);
            $this->mustBeSecondPerson($current, $approval, self::MOVE);
            $reason = self::trimmed($reason);

            if ($reason === '') {
                throw new NoReasonToDecline;
            }

            $this->close($approval, self::MOVE, Actor::staff((string) $current->getKey()), $current, $this->clock->now(), $reason);

            return $this->read($approval);
        });
    }
}
