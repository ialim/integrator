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

/**
 * Whoever asked for a change takes it back while it still waits (AD-23), so
 * a new one can be asked. Nobody else can.
 */
#[NeedsCapability(StaffCapabilities::USE_APPROVALS)]
final class WithdrawApproval extends ApprovalAction
{
    public const MOVE = 'withdraw';

    /**
     * @throws TransitionRefused when it is already closed, has lapsed, or somebody else asked for it
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when no such request exists
     */
    public function handle(Model $actor, string $approvalId): Approval
    {
        return $this->transaction(function () use ($actor, $approvalId): Approval {
            $current = $this->lockActor($actor);
            app(LockPendingApproval::class)->handle($approvalId);
            $approval = $this->stillWaiting($approvalId, self::MOVE);

            if ($current->getKey() !== $approval->requested_by) {
                throw $this->refuse($approval, 'status', self::MOVE, 'Nothing was changed: only the person who asked for this can withdraw it.');
            }

            $this->close($approval, self::MOVE, Actor::staff((string) $current->getKey()), $current, $this->clock->now(), null);

            return $this->read($approval);
        });
    }
}
