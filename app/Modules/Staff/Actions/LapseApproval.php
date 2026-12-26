<?php

namespace App\Modules\Staff\Actions;

use App\Modules\Shared\Capabilities\NeedsNoCapability;
use Illuminate\Database\Eloquent\Model;

/**
 * Lapses the change that waits about a record, if one does, because the
 * record has changed under it (AD-23). A nested Action: the calling Action
 * changed the record and holds its lock and the waiting request's.
 */
#[NeedsNoCapability('Nested inside the Action that changed the record, which has already checked its own capability')]
final class LapseApproval extends ApprovalAction
{
    /**
     * @param  string  $why  in a sentence, naming nobody: whoever asked reads it
     */
    public function handle(Model $actor, string $kind, string $aboutId, string $why): void
    {
        $this->transaction(fn () => $this->lapseWaiting($kind, $aboutId, $actor, $why));
    }
}
