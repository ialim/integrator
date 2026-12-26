<?php

namespace App\Modules\Staff\Actions;

use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Locks\LockStaffMember;
use App\Modules\Staff\Queries\Approval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * Records that a second person approved a change (AD-23). A nested Action: a
 * module's Approve Action holds the locks on both people, on the record the
 * change is about and on the request, calls this, and then makes the change
 * in the same transaction, so neither happens without the other.
 */
#[NeedsNoCapability('Nested inside a module\'s Approve Action, which checks its capability; the kind\'s own is checked again here')]
final class RecordApproval extends ApprovalAction
{
    public const MOVE = 'approve';

    /**
     * @throws NoteRefused when the note holds words this kind does not allow to be kept
     * @throws TransitionRefused when it is already closed, has lapsed, or is $actor's own
     * @throws AuthorizationException when $actor may not decide this kind
     * @throws ModelNotFoundException when no such request of $kind exists
     */
    public function handle(Model $actor, string $kind, string $approvalId, #[SensitiveParameter] string $note): Approval
    {
        return $this->transaction(function () use ($actor, $kind, $approvalId, $note): Approval {
            $this->assertLocked(LockStaffMember::ROOT, (string) $actor->getKey());
            $approval = $this->stillWaiting($approvalId, self::MOVE);

            if ($approval->kind !== $kind) {
                throw (new ModelNotFoundException)->setModel($approval::class, [$approvalId]);
            }

            $this->mustBeSecondPerson($actor, $approval, self::MOVE);
            $note = self::trimmed($note);
            $this->close($approval, self::MOVE, Actor::staff((string) $actor->getKey()), $actor, $this->clock->now(), $note === '' ? null : $note);

            return $this->read($approval);
        });
    }
}
