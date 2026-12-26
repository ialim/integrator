<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Approvals\SupplierBankDetailsChange;
use App\Modules\Catalogue\BankDetails\BankDetails;
use App\Modules\Catalogue\BankDetails\BankDetailsUnreadable;
use App\Modules\Catalogue\BankDetails\BankDetailsVault;
use App\Modules\Catalogue\BankDetails\ShowReason;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\SupplierBankApproval;
use App\Modules\Catalogue\Models\SupplierBankDetails;
use App\Modules\Catalogue\Models\SupplierBankShowing;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Admin or Finance shows a Supplier's bank details in full, those in force or
 * those that wait for Finance (FR-53, AD-27): the only way to read them. It
 * needs a reason code. Every time is audited with the code and a keyed
 * hash, never the details, and nothing is returned unless that row is saved.
 */
#[NeedsCapability(CatalogueCapabilities::SHOW_BANK_DETAILS)]
final class ShowSupplierBankDetails extends SupplierAction
{
    public const AUDIT_ACTION = 'catalogue.supplier_bank_details_shown';

    public const NOTE_MAX = 500;

    public function __construct(
        private readonly Clock $clock,
        private readonly BankDetailsVault $vault,
        private readonly SupplierBankAccounts $accounts,
        private readonly PendingApprovals $approvals,
    ) {}

    /**
     * @param  string  $detailsId  the details the person was offered, masked
     * @param  string  $code  a {@see ShowReason}
     * @param  string  $note  needed with "Other"; not read with another code
     *
     * @throws InvalidBankDetails when the code or its note is refused
     * @throws BankDetailsRefused when they are neither in force nor waiting now, or the key is missing or wrong
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Supplier does not exist
     */
    public function handle(Model $actor, string $supplierId, string $detailsId, string $code, #[SensitiveParameter] string $note = ''): BankDetails
    {
        return $this->transaction(function () use ($actor, $supplierId, $detailsId, $code, $note): BankDetails {
            [$current, $supplier] = $this->lockActorAndSupplier($actor, $supplierId);
            $row = Str::isUuid($detailsId) ? SupplierBankDetails::query()->where('supplier_id', $supplier->id)->find($detailsId) : null;
            $which = match (true) {
                $row === null => null,
                SupplierBankApproval::inForceFor($supplier->id)?->details_id === $row->id => 'the details in force',
                $this->approvals->waitingAbout(SupplierBankDetailsChange::KIND, $supplier->id)?->changeId === $row->id => 'the details waiting for Finance',
                default => null,
            };

            if ($row === null || $which === null) {
                throw new BankDetailsRefused('Nothing was shown: these details are no longer in force or waiting. See how they stand now.');
            }

            $reason = ShowReason::tryFrom($code) ?? throw new InvalidBankDetails(['reason_code' => 'Choose why you need the full details.']);
            $note = $reason === ShowReason::Other ? $this->note($note, $supplier->id) : null;

            try {
                $details = $this->vault->open($row->sealed, $row->id, $row->supplier_id);
                $hash = $this->vault->keyedHash($details);
            } catch (BankDetailsUnreadable) {
                throw new BankDetailsRefused('Nothing was shown: '.BankDetailsUnreadable::WORDS);
            }

            $by = (string) $current->getKey();
            $showing = new SupplierBankShowing;
            $showing->forceFill(['details_id' => $row->id, 'shown_to' => $by, 'shown_at' => $this->clock->now()])->save();
            $this->audit(Actor::staff($by), self::AUDIT_ACTION, $supplier, [
                'shown' => $which,
                'bank_details' => $hash,
                'reason_code' => $reason->label(),
                ...($note === null ? [] : ['note' => $note]),
            ]);

            return $details;
        });
    }

    /**
     * @throws InvalidBankDetails
     */
    private function note(#[SensitiveParameter] string $note, string $supplierId): string
    {
        $note = self::trimmed($note);
        $refusal = match (true) {
            $note === '' => 'Say in the note why you need them.',
            mb_strlen($note) > self::NOTE_MAX => 'Keep the note to '.self::NOTE_MAX.' characters or fewer.',
            default => $this->accounts->refusalOf($note, $supplierId),
        };

        return $refusal === null ? $note : throw new InvalidBankDetails(['note' => $refusal]);
    }
}
