<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Approvals\VatRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Models\VatRateRequest;
use App\Modules\Pricing\Queries\PricingRules;
use App\Modules\Pricing\Queries\RulePercent;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\RecordApproval;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * A Finance member or another Admin approves the VAT rate change that waits
 * for them (FR-19, AD-23). The only place the VAT rate changes: it is in
 * force at once, and every Selling Price follows. The audit trail names both
 * people, who are locked together before the setting.
 */
#[NeedsCapability(PricingCapabilities::APPROVE_VAT)]
final class ApproveVatRateChange extends VatRateAction
{
    public const AUDIT_ACTION = 'pricing.vat_rate_approved';

    public function __construct(
        private readonly PendingApprovals $approvals,
        private readonly RecordApproval $record,
        private readonly PricingRules $rules,
    ) {}

    /**
     * @throws TransitionRefused when it is already closed, has lapsed, or is $actor's own
     * @throws ChangeNoLongerApplies when the VAT rate is not the one it was asked against
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when no such request exists
     */
    public function handle(Model $actor, string $approvalId, string $note = ''): RulePercent
    {
        return $this->transaction(function () use ($actor, $approvalId, $note): RulePercent {
            // Who asked never changes, so it can be read before the locks.
            $askedBy = $this->approvals->find($approvalId)?->requestedBy;
            $current = $this->lockActor($actor, ...($askedBy === null ? [] : [$askedBy]));
            $row = $this->lockVatRate();
            app(LockPendingApproval::class)->handle($approvalId);

            $approval = $this->record->handle($current, VatRateChange::KIND, $approvalId, $note);
            $request = VatRateRequest::query()->findOrFail($approval->changeId);

            if ($row->percent !== $request->against_percent) {
                throw new ChangeNoLongerApplies('Nothing was changed: the VAT rate is no longer the one this was asked against. Decline it, and it can be asked again.');
            }

            $row->forceFill(['percent' => $request->percent])->save();
            $this->audit(Actor::staff((string) $current->getKey()), self::AUDIT_ACTION, $row, [
                'vat_percent' => ['from' => Percentage::plain($request->against_percent), 'to' => Percentage::plain($request->percent)],
                'asked_by' => $approval->requestedBy,
                'reason' => $approval->reason,
            ]);

            return $this->rules->vatRate();
        });
    }
}
