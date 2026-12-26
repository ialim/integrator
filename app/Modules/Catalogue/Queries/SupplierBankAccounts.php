<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Approvals\SupplierBankDetailsChange;
use App\Modules\Catalogue\BankDetails\BankDetails;
use App\Modules\Catalogue\BankDetails\BankDetailsUnreadable;
use App\Modules\Catalogue\BankDetails\BankDetailsVault;
use App\Modules\Catalogue\Models\SupplierBankApproval;
use App\Modules\Catalogue\Models\SupplierBankDetails;
use App\Modules\Catalogue\Models\SupplierBankShowing;
use App\Modules\Shared\Audit\ActorNames;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use SensitiveParameter;

/**
 * Reads Suppliers' bank details for the console, masked at most: nothing here
 * returns a full account number, which only ShowSupplierBankDetails does.
 * Staff-only: no Integrator surface or API reads it.
 */
final class SupplierBankAccounts
{
    private const HOLDS_NUMBER = 'Take the account number out. This is kept on record, where no account number may be.';

    private const CANNOT_CHECK = 'Take out any long number or date written in figures. The bank details cannot be read here, so these words cannot be checked for an account number.';

    public function __construct(
        private readonly Clock $clock,
        private readonly BankDetailsVault $vault,
        private readonly PendingApprovals $approvals,
        private readonly ActorNames $names,
    ) {}

    public function standing(string $supplierId): BankDetailsStanding
    {
        return $this->standings([$supplierId])[$supplierId];
    }

    /**
     * @param  list<string>  $supplierIds
     * @return array<string, BankDetailsStanding> Supplier id => how it stands
     */
    public function standings(array $supplierIds): array
    {
        $inForce = SupplierBankApproval::query()->whereIn('supplier_id', $supplierIds)->distinct()->pluck('supplier_id')->all();
        $waiting = $this->approvals->waitingAmong(SupplierBankDetailsChange::KIND, $supplierIds);
        $standings = [];

        foreach ($supplierIds as $id) {
            $standings[$id] = new BankDetailsStanding(in_array($id, $inForce, true), in_array($id, $waiting, true));
        }

        return $standings;
    }

    /** The details in force, masked, and who agreed to them; null when there are none. */
    public function inForce(string $supplierId): ?MaskedBankDetails
    {
        $approval = SupplierBankApproval::inForceFor($supplierId);

        if ($approval === null) {
            return null;
        }

        $names = $this->names->namesOf([$approval->approved_by, $approval->asked_by]);
        $who = fn (string $id): string => $names[$id] ?? 'a staff member';

        return $this->masked($approval->details, "Approved by {$who($approval->approved_by)} on ".Format::dateTime($approval->approved_at, $this->clock->now()).". Asked for by {$who($approval->asked_by)}.");
    }

    /** The change that waits for Finance; null when none does. */
    public function request(string $supplierId): ?Approval
    {
        return $this->approvals->waitingAbout(SupplierBankDetailsChange::KIND, $supplierId);
    }

    /** The details a request asks for, masked. */
    public function asked(Approval $request): MaskedBankDetails
    {
        return $this->masked(SupplierBankDetails::query()->findOrFail($request->changeId));
    }

    /**
     * The person's own last request, when it was declined or lapsed and no
     * other details have been approved since.
     */
    public function lastRefused(string $supplierId, string $staffMemberId): ?Approval
    {
        $last = $this->approvals->lastAskedBy($staffMemberId, SupplierBankDetailsChange::KIND, $supplierId);

        if ($last === null || ! ($last->isDeclined() || $last->isLapsed())) {
            return null;
        }

        $approvedAt = SupplierBankApproval::inForceFor($supplierId)?->approved_at;

        return $approvedAt === null || $last->closedAt?->greaterThanOrEqualTo($approvedAt) === true ? $last : null;
    }

    /** Whether the staff member has shown these details in full. */
    public function hasShown(string $detailsId, string $staffMemberId): bool
    {
        return SupplierBankShowing::query()->where('details_id', $detailsId)->where('shown_to', $staffMemberId)->exists();
    }

    /**
     * Why $words cannot be kept on record: they hold an account number of the
     * Supplier's, in force or ever asked for. Null when they can. Where a
     * number cannot be read, any long run of digits is refused, saying so.
     *
     * @param  BankDetails|null  $typed  the details being typed
     */
    public function refusalOf(#[SensitiveParameter] string $words, string $supplierId, #[SensitiveParameter] ?BankDetails $typed = null): ?string
    {
        if ($typed?->numberIsIn($words) === true) {
            return self::HOLDS_NUMBER;
        }

        $allRead = true;

        foreach (SupplierBankDetails::query()->where('supplier_id', $supplierId)->get() as $row) {
            try {
                if ($this->vault->open($row->sealed, $row->id, $row->supplier_id)->numberIsIn($words)) {
                    return self::HOLDS_NUMBER;
                }
            } catch (BankDetailsUnreadable) {
                $allRead = false;
            }
        }

        return $allRead || preg_match('/[0-9]{6}/', BankDetails::squeezed($words)) !== 1 ? null : self::CANNOT_CHECK;
    }

    /**
     * How many stored details there are, and how many the key opens: the
     * restore drill's check. Says nothing of any of them.
     *
     * @return array{stored: int, open: int}
     */
    public function countOpening(): array
    {
        $stored = $open = 0;

        foreach (SupplierBankDetails::query()->lazyById() as $row) {
            $stored++;

            try {
                $this->vault->open($row->sealed, $row->id, $row->supplier_id);
                $open++;
            } catch (BankDetailsUnreadable) {
                // Counted as stored and not open.
            }
        }

        return ['stored' => $stored, 'open' => $open];
    }

    private function masked(SupplierBankDetails $row, ?string $approved = null): MaskedBankDetails
    {
        try {
            $details = $this->vault->open($row->sealed, $row->id, $row->supplier_id);
        } catch (BankDetailsUnreadable) {
            return new MaskedBankDetails($row->id, false, approved: $approved);
        }

        return new MaskedBankDetails($row->id, true, $details->bankName, $details->accountName, BankDetails::CURRENCIES[$details->currency] ?? $details->currency, $details->lastFour(), $approved);
    }
}
