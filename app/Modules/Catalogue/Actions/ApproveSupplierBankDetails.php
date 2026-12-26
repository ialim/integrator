<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Approvals\SupplierBankDetailsChange;
use App\Modules\Catalogue\BankDetails\BankDetailsUnreadable;
use App\Modules\Catalogue\BankDetails\BankDetailsVault;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Events\SupplierBankDetailsApproved;
use App\Modules\Catalogue\Locks\LockSupplier;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierBankApproval;
use App\Modules\Catalogue\Models\SupplierBankDetails;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\NoteRefused;
use App\Modules\Staff\Actions\RecordApproval;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * A Finance member agrees to a Supplier's bank details (FR-81, AD-23,
 * AD-27). The only place they take effect: in force at once, in place of any
 * before. No Admin can, and Finance only after showing these very details in
 * full. The audit row names both people and holds keyed hashes.
 *
 * Both people are locked first, because the new row names both; then the
 * Supplier and the request, in the fixed order.
 */
#[NeedsCapability(CatalogueCapabilities::APPROVE_BANK_DETAILS)]
final class ApproveSupplierBankDetails extends SupplierAction
{
    public const AUDIT_ACTION = 'catalogue.supplier_bank_details_approved';

    public function __construct(
        private readonly Clock $clock,
        private readonly BankDetailsVault $vault,
        private readonly SupplierBankAccounts $accounts,
        private readonly PendingApprovals $approvals,
        private readonly RecordApproval $record,
    ) {}

    /**
     * @return string the Supplier's legal name
     *
     * @throws TransitionRefused when it is already closed, has lapsed, or is $actor's own
     * @throws ChangeNoLongerApplies when $actor has not shown the details in full, or the key does not open them
     * @throws NoteRefused when the note holds an account number
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when no such request exists
     */
    public function handle(Model $actor, string $approvalId, #[SensitiveParameter] string $note = ''): string
    {
        return $this->transaction(function () use ($actor, $approvalId, $note): string {
            // Who asked, and for what, never change, so they can be read before the locks.
            $request = $this->approvals->find($approvalId);
            $current = $this->lockActor($actor, ...($request === null ? [] : [$request->requestedBy]));

            if ($request === null || $request->kind !== SupplierBankDetailsChange::KIND) {
                throw (new ModelNotFoundException)->setModel(SupplierBankDetails::class, [$approvalId]);
            }

            $asked = SupplierBankDetails::query()->findOrFail($request->changeId);
            app(LockSupplier::class)->handle($asked->supplier_id);
            app(LockPendingApproval::class)->handle($approvalId);

            $this->record->handle($current, SupplierBankDetailsChange::KIND, $approvalId, $note);
            $by = (string) $current->getKey();

            if (! $this->accounts->hasShown($asked->id, $by)) {
                throw new ChangeNoLongerApplies('Nothing was changed: '.SupplierBankDetailsChange::SHOW_FIRST);
            }

            $before = SupplierBankApproval::inForceFor($asked->supplier_id);

            try {
                $hashes = [
                    'from' => $before === null ? null : $this->keyedHash($before->details),
                    'to' => $this->keyedHash($asked),
                ];
            } catch (BankDetailsUnreadable) {
                throw new ChangeNoLongerApplies('Nothing was changed: '.BankDetailsUnreadable::WORDS);
            }

            $now = $this->clock->now();
            $approved = new SupplierBankApproval;
            $approved->forceFill([
                'details_id' => $asked->id,
                'supplier_id' => $asked->supplier_id,
                'version' => ($before->version ?? 0) + 1,
                'asked_by' => $asked->asked_by,
                'approved_by' => $by,
                'approved_at' => $now,
            ])->save();

            $supplier = Supplier::query()->findOrFail($asked->supplier_id);
            $this->audit(Actor::staff($by), self::AUDIT_ACTION, $supplier, [
                'bank_details' => $hashes,
                'asked_by' => $asked->asked_by,
                'reason' => $request->reason,
            ]);
            $this->emit(new SupplierBankDetailsApproved($supplier->id, $approvalId, $asked->asked_by, $by, $now, $before !== null));

            return $supplier->legal_name;
        });
    }

    /**
     * @throws BankDetailsUnreadable
     */
    private function keyedHash(SupplierBankDetails $row): string
    {
        return $this->vault->keyedHash($this->vault->open($row->sealed, $row->id, $row->supplier_id));
    }
}
