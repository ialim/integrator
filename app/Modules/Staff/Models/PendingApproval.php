<?php

namespace App\Modules\Staff\Models;

use App\Modules\Shared\Support\HasUuidV7;
use App\Modules\Staff\StatusTables\ApprovalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One change waiting for a second person, or how that ended (AD-23). Written
 * only by the approval Actions; a database trigger refuses any edit of what
 * was asked, any change once it is closed, and any delete.
 *
 * @property string $id
 * @property string $kind
 * @property string $about_id the record the change is about; one change of a kind waits about it at a time
 * @property string $change_id the declaring module's own record of what was asked
 * @property string $requested_by
 * @property CarbonImmutable $requested_at
 * @property string $reason
 * @property CarbonImmutable $expires_at
 * @property ApprovalStatus $status
 * @property ?string $closed_by the person who decided or withdrew it; null when it lapsed
 * @property ?CarbonImmutable $closed_at
 * @property ?string $closing_note the approver's note, the reason it was declined, or why it lapsed
 */
final class PendingApproval extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'pending_approvals';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'status' => ApprovalStatus::class,
            'closed_at' => 'immutable_datetime',
        ];
    }
}
