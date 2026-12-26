<?php

namespace App\Modules\Staff\Actions;

use App\Modules\Shared\Actions\Action;
use App\Modules\Shared\Approvals\GuardedChange;
use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\CapabilityCheck;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Locks\LockStaffMember;
use App\Modules\Staff\Models\PendingApproval;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use App\Modules\Staff\StatusTables\ApprovalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use SensitiveParameter;

/**
 * What the Actions on a change that needs a second person share (AD-23):
 * whether it still waits, whether this person may decide it, and closing it
 * with its audit row. Every check reads the row under its lock.
 */
abstract class ApprovalAction extends Action
{
    public function __construct(
        protected readonly Clock $clock,
        protected readonly PendingApprovals $approvals,
        protected readonly TwoPersonChanges $changes,
        private readonly CapabilityCheck $capabilities,
    ) {}

    /** The acting staff member, locked, holding the capability the Action declares. */
    protected function lockActor(Model $actor): Model
    {
        $id = (string) $actor->getKey();
        $current = app(LockStaffMember::class)->handle($id)[$id] ?? throw new AuthorizationException('Only an active staff member can do this. Nothing was changed.');
        $this->authorizeCapability($current);

        return $current;
    }

    /**
     * The request, held under its lock and still waiting.
     *
     * @throws TransitionRefused saying who closed it and when, or that it lapsed
     * @throws ModelNotFoundException
     */
    protected function stillWaiting(string $id, string $move): PendingApproval
    {
        $this->assertLocked(LockPendingApproval::ROOT, $id);
        $approval = PendingApproval::query()->findOrFail($id);
        $read = $this->read($approval);

        if (! $read->isWaiting()) {
            throw $this->refuse($approval, 'status', $move, $read->closedWords());
        }

        return $approval;
    }

    /**
     * Refuses a person who may not decide this kind, or who asked for it.
     *
     * @throws AuthorizationException
     * @throws TransitionRefused
     */
    protected function mustBeSecondPerson(Model $actor, PendingApproval $approval, string $move): void
    {
        $this->capabilities->authorize($actor, $this->changes->of($approval->kind)->capability());

        if ($actor->getKey() === $approval->requested_by) {
            throw $this->refuse($approval, 'status', $move, 'Nothing was changed: you asked for this, so somebody else must decide it.');
        }
    }

    /**
     * Closes $approval with $move and audits it, naming who asked beside who
     * closed it.
     *
     * @param  Model|null  $by  who decided or withdrew it; null when it lapses
     * @param  string|null  $note  kept with it, and shown to whoever asked
     *
     * @throws NoteRefused when a person wrote words this kind of change does not allow to be kept
     */
    protected function close(PendingApproval $approval, string $move, Actor $actor, ?Model $by, CarbonImmutable $at, #[SensitiveParameter] ?string $note): void
    {
        $change = $this->changes->of($approval->kind);

        if ($by !== null && $note !== null && $change instanceof GuardedChange) {
            $refusal = $change->refuseNote($approval->change_id, $note);

            if ($refusal !== null) {
                throw new NoteRefused($refusal);
            }
        }

        $to = $this->move($approval, 'status', $move);

        if (! $to instanceof ApprovalStatus) {
            throw new LogicException('A change that needs a second person ends in an ApprovalStatus.');
        }

        $approval->forceFill(['closed_by' => $by?->getKey(), 'closed_at' => $at, 'closing_note' => $note])->save();
        $this->audit($actor, "approvals.change_{$to->value}", $approval, [
            'change' => $change->describe($approval->change_id)->title,
            'status' => ['from' => ApprovalStatus::Waiting->value, 'to' => $to->value],
            'asked_by' => $approval->requested_by,
            ...($note === null ? [] : [$to === ApprovalStatus::Approved ? 'note' : 'reason' => $note]),
        ]);
    }

    /**
     * Lapses the change of $kind that waits about a record, if one does: at
     * its expiry when that has passed, otherwise now, for $why. The calling
     * Action holds its lock.
     */
    protected function lapseWaiting(string $kind, string $aboutId, ?Model $by, ?string $why): void
    {
        $approval = PendingApproval::query()->where('kind', $kind)->where('about_id', $aboutId)->where('status', ApprovalStatus::Waiting->value)->first();

        if ($approval === null) {
            return;
        }

        $this->assertLocked(LockPendingApproval::ROOT, $approval->id);
        $now = $this->clock->now();

        if ($now->greaterThanOrEqualTo($approval->expires_at)) {
            $this->close($approval, 'lapse', Actor::system(), null, $approval->expires_at, PendingApprovals::NOT_DECIDED);
        } elseif ($by !== null && $why !== null) {
            $this->close($approval, 'lapse', Actor::staff((string) $by->getKey()), null, $now, $why);
        }
    }

    protected function read(PendingApproval $approval): Approval
    {
        return $this->approvals->find($approval->id) ?? throw new LogicException("The request {$approval->id} cannot be read.");
    }

    /** What was typed, without the space around it. */
    protected static function trimmed(string $typed): string
    {
        return (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $typed);
    }
}
