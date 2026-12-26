<?php

namespace App\Modules\Shared\Approvals;

use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/**
 * A kind of change that asks more of the second person than a role (AD-23):
 * they may have to do something before they can approve, and some words must
 * not be kept in a note. Staff asks before it offers Approve and before it
 * keeps a note; the module's Approve Action checks the first again itself.
 */
interface GuardedChange extends TwoPersonChange
{
    /** Why $actor, who can decide this kind, cannot approve this change yet, in a sentence; null when they can. */
    public function notYet(Model $actor, string $changeId): ?string;

    /**
     * Why $note, an approver's note or a reason for declining, cannot be
     * kept, in a sentence that does not repeat what is wrong; null when it can.
     */
    public function refuseNote(string $changeId, #[SensitiveParameter] string $note): ?string;
}
