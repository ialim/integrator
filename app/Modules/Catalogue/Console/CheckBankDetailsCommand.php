<?php

namespace App\Modules\Catalogue\Console;

use App\Modules\Catalogue\BankDetails\BankDetailsVault;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use Illuminate\Console\Command;

/**
 * Says how many stored Supplier bank details open with the key set here, and
 * prints none of them: the restore drill's proof that the escrowed key is
 * the right one (AD-27). With none stored, says only whether the key is usable.
 */
final class CheckBankDetailsCommand extends Command
{
    protected $signature = 'suppliers:check-bank-details';

    protected $description = 'Count the stored Supplier bank details that open with the bank-details key, printing none';

    public function handle(SupplierBankAccounts $accounts, BankDetailsVault $vault): int
    {
        ['stored' => $stored, 'open' => $open] = $accounts->countOpening();

        if ($stored === 0 && ! $vault->hasUsableKey()) {
            $this->components->error('There is no usable key: SUPPLIER_BANK_DETAILS_KEY is missing, malformed or the same as APP_KEY. No Supplier bank details are stored.');

            return self::FAILURE;
        }

        if ($stored === 0) {
            $this->components->warn('No Supplier bank details are stored, so the key was not tested against any. It is usable.');

            return self::SUCCESS;
        }

        if ($open === $stored) {
            $this->components->info("{$open} of {$stored} stored Supplier bank details open with this key.");

            return self::SUCCESS;
        }

        $this->components->error("{$open} of {$stored} stored Supplier bank details open with this key. SUPPLIER_BANK_DETAILS_KEY is missing, or is not the key they were sealed under.");

        return self::FAILURE;
    }
}
