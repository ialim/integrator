<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Approvals\SupplierBankDetailsChange;
use App\Modules\Catalogue\BankDetails\BankDetails;
use App\Modules\Catalogue\BankDetails\BankDetailsUnreadable;
use App\Modules\Catalogue\BankDetails\BankDetailsVault;
use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\SupplierBankApproval;
use App\Modules\Catalogue\Models\SupplierBankDetails;
use App\Modules\Catalogue\Queries\SupplierBankAccounts;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Actions\OpenApproval;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * An Admin asks Finance to agree to a Supplier's bank details (FR-81, AD-23,
 * AD-27). They are typed whole, sealed and saved, and nothing in force
 * changes: that happens only inside {@see ApproveSupplierBankDetails}. One
 * request a Supplier waits at a time, for 7 days.
 */
#[NeedsCapability(CatalogueCapabilities::REQUEST_BANK_DETAILS)]
final class RequestSupplierBankDetails extends SupplierAction
{
    public const LAPSES_AFTER_DAYS = 7;

    /** The shortest account number: a mask never shows a whole one, and a reason can be searched for it. */
    private const NUMBER_MIN = 6;

    private const NAME_MAX = 200;

    private const ADDRESS_MAX = 500;

    public function __construct(
        private readonly Clock $clock,
        private readonly BankDetailsVault $vault,
        private readonly SupplierBankAccounts $accounts,
        private readonly PendingApprovals $approvals,
        private readonly OpenApproval $open,
    ) {}

    /**
     * @param  array<string, mixed>  $details  currency, bank_name, account_name, account_number and, for US dollars, swift and bank_address
     *
     * @throws InvalidBankDetails when a detail or the reason is refused
     * @throws BankDetailsRefused when a request already waits, or the key is missing or wrong
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Supplier does not exist
     */
    public function handle(Model $actor, string $supplierId, #[SensitiveParameter] array $details, #[SensitiveParameter] string $reason): Approval
    {
        return $this->transaction(function () use ($actor, $supplierId, $details, $reason): Approval {
            [$current, $supplier] = $this->lockActorAndSupplier($actor, $supplierId);
            app(LockPendingApproval::class)->waitingAbout(SupplierBankDetailsChange::KIND, $supplier->id);
            $waiting = $this->approvals->waitingAbout(SupplierBankDetailsChange::KIND, $supplier->id);

            if ($waiting !== null) {
                throw new BankDetailsRefused("Nothing was asked: {$waiting->requestedByName} already asked for a change of these bank details {$waiting->askedWhen()}, and it still waits for Finance. Only one waits at a time.");
            }

            $this->mustHaveTheKey($supplier->id);
            [$typed, $reason] = $this->read($supplier->id, $details, $reason);
            $id = Id::generate();
            $row = new SupplierBankDetails;
            $row->forceFill([
                'id' => $id,
                'supplier_id' => $supplier->id,
                'sealed' => $this->vault->seal($typed, $id, $supplier->id),
                'asked_by' => (string) $current->getKey(),
                'asked_at' => $this->clock->now(),
            ])->save();

            return $this->open->handle($current, SupplierBankDetailsChange::KIND, $supplier->id, $id, $reason, $this->clock->now()->addDays(self::LAPSES_AFTER_DAYS));
        });
    }

    /**
     * Refuses when the key is missing, or does not open what is already
     * stored: details sealed under a second key would split the records.
     *
     * @throws BankDetailsRefused
     */
    private function mustHaveTheKey(string $supplierId): void
    {
        if (! $this->vault->hasUsableKey()) {
            throw new BankDetailsRefused('Nothing was asked: '.BankDetailsUnreadable::WORDS);
        }

        $stored = [SupplierBankApproval::inForceFor($supplierId)?->details, SupplierBankDetails::query()->orderByDesc('id')->first()];

        try {
            foreach (array_filter($stored) as $row) {
                $this->vault->open($row->sealed, $row->id, $row->supplier_id);
            }
        } catch (BankDetailsUnreadable) {
            throw new BankDetailsRefused('Nothing was asked: '.BankDetailsUnreadable::WORDS);
        }
    }

    /**
     * The typed details and the reason, tidied.
     *
     * @param  array<string, mixed>  $typed
     * @return array{0: BankDetails, 1: string}
     *
     * @throws InvalidBankDetails with every refusal, in the form's order
     */
    private function read(string $supplierId, #[SensitiveParameter] array $typed, #[SensitiveParameter] string $reason): array
    {
        $errors = [];
        $text = fn (string $field): string => is_string($typed[$field] ?? null) ? self::trimmed((string) preg_replace('/[\s\p{Z}]+/u', ' ', $typed[$field])) : '';
        // Banks print numbers and codes in groups.
        $code = fn (string $field): string => strtoupper((string) preg_replace('/[\s\p{Z}-]+/u', '', $text($field)));
        $line = function (string $field, string $words, int $max) use (&$errors, $text): string {
            $value = $text($field);

            if ($value === '') {
                $errors[$field] = "Enter the {$words}.";
            } elseif (mb_strlen($value) > $max) {
                $errors[$field] = "Keep the {$words} to {$max} characters or fewer.";
            }

            return $value;
        };

        $number = $code('account_number');
        // The number alone, when it is long enough to look for in other words.
        $sought = mb_strlen(BankDetails::squeezed($number)) < self::NUMBER_MIN ? null : new BankDetails('', '', '', $number);
        // A name is read on the page beside the masked number.
        $name = function (string $field, string $words) use (&$errors, $line, $sought): string {
            $value = $line($field, $words, self::NAME_MAX);

            if (! isset($errors[$field]) && $sought?->numberIsIn($value) === true) {
                $errors[$field] = "Take the account number out of the {$words}. It belongs only in its own field.";
            }

            return $value;
        };

        $currency = $text('currency');
        $isDollars = $currency === BankDetails::USD;

        if (! isset(BankDetails::CURRENCIES[$currency])) {
            $errors['currency'] = 'Choose the currency of the account: naira or US dollars.';
        }

        $bankName = $name('bank_name', 'bank\'s name');
        $accountName = $name('account_name', 'account name');

        if ($number === '') {
            $errors['account_number'] = 'Enter the account number.';
        } elseif ($currency === BankDetails::NGN && preg_match('/^[0-9]{10}$/D', $number) !== 1) {
            $errors['account_number'] = 'A naira account number has exactly 10 digits. Check it and type it again.';
        } elseif ($isDollars && preg_match('/^[A-Z0-9]{'.self::NUMBER_MIN.',34}$/D', $number) !== 1) {
            $errors['account_number'] = 'A US dollar account number has '.self::NUMBER_MIN.' to 34 letters and digits. Check it and type it again.';
        }

        $swift = $bankAddress = null;

        if ($isDollars) {
            $swift = $code('swift');

            if ($swift === '') {
                $errors['swift'] = 'Enter the SWIFT or BIC code.';
            } elseif (preg_match('/^[A-Z0-9]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $swift) !== 1) {
                $errors['swift'] = 'A SWIFT or BIC code has 8 or 11 letters and digits, with the country\'s two letters in fifth and sixth place.';
            }

            $bankAddress = $line('bank_address', 'bank\'s address', self::ADDRESS_MAX);
        }

        $reason = self::trimmed($reason);

        if ($reason === '') {
            $errors['reason'] = 'Give a reason for the change. Finance reads it before agreeing.';
        } else {
            $refusal = $this->accounts->refusalOf($reason, $supplierId, $sought);

            if ($refusal !== null) {
                $errors['reason'] = $refusal;
            }
        }

        if ($errors !== []) {
            throw new InvalidBankDetails($errors);
        }

        return [new BankDetails($currency, $bankName, $accountName, $number, $swift, $bankAddress), $reason];
    }
}
