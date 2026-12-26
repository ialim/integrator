<?php

namespace App\Modules\Shared\Approvals;

use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * One kind of change that needs a second person (AD-23), as its module fills
 * it in, so Staff's Approvals page can draw and decide it without importing
 * that module (AD-2). Asking for the change is the module's own Request
 * Action; the waiting, declining and withdrawing are Staff's.
 */
interface TwoPersonChange
{
    /** The capability a person needs to approve or decline this kind. */
    public function capability(): string;

    /**
     * The change in words, for a person who can decide it. The audit trail
     * keeps its title, so a title holds no personal or secret value.
     *
     * @param  string  $changeId  the module's own record of what was asked
     */
    public function describe(string $changeId): ChangeWords;

    /**
     * Calls the module's Approve Action, the only place the change takes
     * effect. It checks the person, the state, the expiry and the change's
     * own guards again, under locks.
     *
     * @return string what happened, in a sentence for the screen
     *
     * @throws TransitionRefused when it is already decided, has lapsed, or is $actor's own
     * @throws ChangeNoLongerApplies when one of the change's own guards refuses it now
     * @throws AuthorizationException when $actor may not decide this kind
     */
    public function approve(Model $actor, string $approvalId, string $note): string;
}
