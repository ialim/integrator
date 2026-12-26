<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Actions\ApproveSupplier;
use App\Modules\Catalogue\Actions\ApproveSupplierWithReason;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Catalogue\Queries\Suppliers;
use App\Modules\Shared\Providers\ProviderErrored;
use App\Modules\Staff\Models\StaffMember;
use Aws\Exception\AwsException;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\FirstAdminFactory;

/**
 * Three Suppliers, all through the Catalogue Actions by the founder's Admin:
 * one approved against a clear checklist, one approved with a reason while
 * its counterfeit term is missing, and one not approved with gaps, so the
 * Suppliers pages have each state to check. Creates the founder's Admin
 * first when there is none; adds nothing when the Suppliers are already
 * there. Test values only.
 *
 * With object storage configured and answering, the approved Supplier has its
 * papers on file: two versions of its agreement, its CAC and TIN certificates
 * and a distributor letter. Without it, it is approved with a reason.
 *
 * With a bank-details key, its bank details are in force too: the Admin asked
 * and the active Finance member, created when there is none, agreed.
 */
final class SuppliersScenario
{
    public const APPROVED = 'Northgate Distribution Ltd';

    public const APPROVED_WITH_REASON = 'Sentinel Imports Nigeria Ltd';

    public const WITH_GAPS = 'Brightwave Wholesale Ltd';

    public const REASON = 'Counterfeit term agreed by phone; the written term is promised by 31 December.';

    public const NO_STORAGE_REASON = 'Its papers could not be uploaded here: this environment has no object storage.';

    public const NO_KEY_REASON = 'Its bank details could not be kept here: this environment has no bank-details key.';

    public const PAPERS_REFUSED_REASON = 'Its papers were uploaded here, but not every one passed the check.';

    public function __invoke(): void
    {
        ActionFactory::assertAvailable();

        $admin = StaffMember::query()->where('is_founder', true)->first() ?? FirstAdminFactory::new()->create();
        $existing = array_map(fn ($supplier) => $supplier->legalName, app(Suppliers::class)->list());

        if (! in_array(self::APPROVED, $existing, true)) {
            $supplier = SupplierFactory::new()->create(['actor' => $admin]);

            $hasBankDetails = $this->agreeBankDetails($admin, $supplier->id);

            $hasUploadedPapers = $this->filePapers($admin, $supplier->id);

            if (app(Suppliers::class)->find($supplier->id)?->isClear() === true) {
                app(ApproveSupplier::class)->handle($admin, $supplier->id);
            } else {
                app(ApproveSupplierWithReason::class)->handle($admin, $supplier->id, match (true) {
                    ! $hasUploadedPapers => self::NO_STORAGE_REASON,
                    ! $hasBankDetails => self::NO_KEY_REASON,
                    default => self::PAPERS_REFUSED_REASON,
                });
            }
        }

        if (! in_array(self::APPROVED_WITH_REASON, $existing, true)) {
            $supplier = SupplierFactory::new()->create(['actor' => $admin, 'details' => [
                ...SupplierFactory::COMPLETE,
                'legal_name' => self::APPROVED_WITH_REASON,
                'trade_name' => 'Sentinel Imports',
                'counterfeit_terms' => null,
            ]]);
            app(ApproveSupplierWithReason::class)->handle($admin, $supplier->id, self::REASON);
        }

        if (! in_array(self::WITH_GAPS, $existing, true)) {
            SupplierFactory::new()->create(['actor' => $admin, 'details' => [
                'legal_name' => self::WITH_GAPS,
                'returns_terms' => 'Unopened goods within 14 days.',
                'doa_terms' => 'Replaced on proof.',
                'doa_window_days' => '14',
            ]]);
        }
    }

    /** Whether its bank details are in force; false where there is no bank-details key. */
    private function agreeBankDetails(StaffMember $admin, string $supplierId): bool
    {
        if (blank(config('services.supplier_bank_details.key'))) {
            return false;
        }

        SupplierBankDetailsOnFile::required($admin, $supplierId);

        return true;
    }

    /** Whether the papers approval needs were uploaded, accepted or not; false where storage is not configured or does not answer. */
    private function filePapers(StaffMember $admin, string $supplierId): bool
    {
        if (blank(config('filesystems.disks.s3.bucket'))) {
            return false;
        }

        try {
            SupplierPapersOnFile::add($admin, $supplierId, PaperType::Agreement);
            SupplierPapersOnFile::required($admin, $supplierId);
            SupplierPapersOnFile::add($admin, $supplierId, PaperType::DistributorLetter);
        } catch (ProviderErrored|AwsException) {
            return false;
        }

        return true;
    }
}
