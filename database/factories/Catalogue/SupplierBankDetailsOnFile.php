<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Actions\ApproveSupplierBankDetails;
use App\Modules\Catalogue\Actions\RequestSupplierBankDetails;
use App\Modules\Catalogue\Actions\ShowSupplierBankDetails;
use App\Modules\Catalogue\BankDetails\ShowReason;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Queries\Approval;
use Database\Factories\ActionFactory;
use Database\Factories\Staff\ActiveFinanceScenario;

/**
 * A Supplier's bank details, asked for by an Admin and agreed to by Finance
 * through the Catalogue Actions. Needs the bank-details key. Test values
 * only: neither account exists.
 */
final class SupplierBankDetailsOnFile
{
    public const NAIRA = [
        'currency' => 'NGN',
        'bank_name' => 'Example Bank of Lagos',
        'account_name' => 'Northgate Distribution Ltd',
        'account_number' => '0690384417',
    ];

    public const DOLLARS = [
        'currency' => 'USD',
        'bank_name' => 'Example Bank International',
        'account_name' => 'Brightwave Wholesale Limited',
        'account_number' => '771905528823',
        'swift' => 'EXAMNGLA',
        'bank_address' => '14 Test Marina Road, Lagos Island',
    ];

    public const REASON = 'From the bank letter the Supplier signed';

    /**
     * @param  array<string, string>  $details
     */
    public static function ask(StaffMember $admin, string $supplierId, array $details = self::NAIRA): Approval
    {
        ActionFactory::assertAvailable();

        return app(RequestSupplierBankDetails::class)->handle($admin, $supplierId, $details, self::REASON);
    }

    /** Finance shows the details that wait, then agrees to them. */
    public static function agree(StaffMember $finance, string $supplierId, Approval $request): void
    {
        ActionFactory::assertAvailable();
        app(ShowSupplierBankDetails::class)->handle($finance, $supplierId, $request->changeId, ShowReason::Checking->value);
        app(ApproveSupplierBankDetails::class)->handle($finance, $request->id);
    }

    /**
     * @param  array<string, string>  $details
     */
    public static function inForce(StaffMember $admin, StaffMember $finance, string $supplierId, array $details = self::NAIRA): void
    {
        self::agree($finance, $supplierId, self::ask($admin, $supplierId, $details));
    }

    /** What approval needs: details in force, agreed to by the scenario's Finance member, created when there is none. */
    public static function required(StaffMember $admin, string $supplierId): void
    {
        app(ActiveFinanceScenario::class)();
        self::inForce($admin, StaffMember::query()->where('email', ActiveFinanceScenario::EMAIL)->firstOrFail(), $supplierId);
    }
}
