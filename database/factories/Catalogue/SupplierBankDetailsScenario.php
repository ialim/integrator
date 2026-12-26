<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Staff\Models\StaffMember;
use Database\Factories\ActionFactory;

/**
 * US dollar bank details waiting for Finance, for the Supplier with gaps,
 * asked for now by the founder's Admin. Creates the Suppliers first when
 * there are none. Adds nothing when a change waits, or when there is no
 * bank-details key. Test values only.
 */
final class SupplierBankDetailsScenario
{
    public function __invoke(): void
    {
        ActionFactory::assertAvailable();
        app(SuppliersScenario::class)();

        if (blank(config('services.supplier_bank_details.key'))) {
            return;
        }

        foreach (app(Suppliers::class)->list() as $supplier) {
            if ($supplier->legalName === SuppliersScenario::WITH_GAPS && ! app(SupplierBankAccounts::class)->standing($supplier->id)->isWaiting) {
                SupplierBankDetailsOnFile::ask(StaffMember::query()->where('is_founder', true)->firstOrFail(), $supplier->id, SupplierBankDetailsOnFile::DOLLARS);
            }
        }
    }
}
