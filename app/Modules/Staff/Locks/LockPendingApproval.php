<?php

namespace App\Modules\Staff\Locks;

use App\Modules\Shared\Locks\LockAction;
use App\Modules\Staff\Models\PendingApproval;
use App\Modules\Staff\StatusTables\ApprovalStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Locks a change that needs a second person (the `pending_approval`
 * aggregate root) until the Action's transaction ends: after the roots the
 * change itself touches.
 */
final class LockPendingApproval extends LockAction
{
    public const ROOT = 'pending_approval';

    public static function root(): string
    {
        return self::ROOT;
    }

    protected function table(): string
    {
        return (new PendingApproval)->getTable();
    }

    /**
     * @throws ModelNotFoundException when it does not exist
     */
    public function handle(string $id): void
    {
        $this->lockRows([$id]);
    }

    /**
     * Locks the change of $kind that waits about $aboutId, if one does. Call
     * it holding that record's own lock, so no other can start to wait.
     */
    public function waitingAbout(string $kind, string $aboutId): void
    {
        $id = PendingApproval::query()->where('kind', $kind)->where('about_id', $aboutId)->where('status', ApprovalStatus::Waiting->value)->value('id');

        if (is_string($id)) {
            $this->lockRows([$id]);
        }
    }
}
