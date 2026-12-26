<?php

namespace App\Modules\Catalogue\Approvals;

use App\Modules\Catalogue\Actions\ApproveSupplierBankDetails;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Filament\SupplierPage;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierBankApproval;
use App\Modules\Catalogue\Models\SupplierBankDetails;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Approvals\GuardedChange;
use App\Modules\Shared\Filament\ConsoleRail;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/**
 * A Supplier's bank details waiting for a Finance member (AD-23, AD-27). Its
 * words name the Supplier and no detail: the approver reads those on the
 * Supplier's page, where showing them is recorded, and cannot approve before
 * they have.
 */
final class SupplierBankDetailsChange implements GuardedChange
{
    public const KIND = 'catalogue.supplier_bank_details';

    public const SHOW_FIRST = 'show these details in full on the Supplier\'s page first, and check them.';

    public function capability(): string
    {
        return CatalogueCapabilities::APPROVE_BANK_DETAILS;
    }

    public function describe(string $changeId): ChangeWords
    {
        $details = SupplierBankDetails::query()->findOrFail($changeId);
        $supplier = Supplier::query()->findOrFail($details->supplier_id);
        $inForce = SupplierBankApproval::inForceFor($supplier->id);

        return new ChangeWords(
            name: "Bank details: {$supplier->legal_name}",
            title: "Bank details of {$supplier->legal_name}",
            rule: 'Bank details always need Finance',
            why: 'Whoever changes these details decides where our money goes. An Admin enters them and a Finance member agrees, so that nobody can redirect a payment alone.',
            effects: [
                $inForce === null
                    ? 'These become the Supplier\'s bank details, in force at once.'
                    : 'These take the place of the Supplier\'s bank details, in force at once. The old ones are no longer used.',
                'The Supplier\'s "Bank details" checklist item is Clear. Its approval does not change.',
                'The audit trail names both of you, and holds no detail.',
            ],
            facts: ['Supplier' => $supplier->legal_name],
            link: [
                'url' => SupplierPage::getUrl(['supplier' => $supplier->id], panel: ConsoleRail::PANEL).'#supplier-bank-heading',
                'label' => "Open the bank details of {$supplier->legal_name}",
            ],
        );
    }

    public function notYet(Model $actor, string $changeId): ?string
    {
        return app(SupplierBankAccounts::class)->hasShown($changeId, (string) $actor->getKey()) ? null : 'Off until you have seen what you are agreeing to: '.self::SHOW_FIRST;
    }

    public function refuseNote(string $changeId, #[SensitiveParameter] string $note): ?string
    {
        $details = SupplierBankDetails::query()->findOrFail($changeId);

        return app(SupplierBankAccounts::class)->refusalOf($note, $details->supplier_id);
    }

    public function approve(Model $actor, string $approvalId, #[SensitiveParameter] string $note): string
    {
        // Resolved here, not in the constructor: the Action needs the registry this class is declared in.
        return 'Approved. '.app(ApproveSupplierBankDetails::class)->handle($actor, $approvalId, $note).' now has these bank details in force.';
    }
}
