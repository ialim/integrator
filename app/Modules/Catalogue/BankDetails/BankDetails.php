<?php

namespace App\Modules\Catalogue\BankDetails;

use Normalizer;
use SensitiveParameter;

/**
 * One Supplier bank account in full (AD-27): held only while it is sealed,
 * checked or shown, never logged, queued or kept on a page. A dump of it
 * shows nothing.
 */
final class BankDetails
{
    public const NGN = 'NGN';

    public const USD = 'USD';

    /** The currencies an account can be in, in words. */
    public const CURRENCIES = [self::NGN => 'Naira (NGN)', self::USD => 'US dollars (USD)'];

    public function __construct(
        #[SensitiveParameter] public readonly string $currency,
        #[SensitiveParameter] public readonly string $bankName,
        #[SensitiveParameter] public readonly string $accountName,
        #[SensitiveParameter] public readonly string $accountNumber,
        /** The SWIFT or BIC code; null for a naira account. */
        #[SensitiveParameter] public readonly ?string $swift = null,
        #[SensitiveParameter] public readonly ?string $bankAddress = null,
    ) {}

    public function lastFour(): string
    {
        return substr($this->accountNumber, -4);
    }

    /** Whether $words hold the account number, however it is spaced or punctuated. */
    public function numberIsIn(#[SensitiveParameter] string $words): bool
    {
        return str_contains(self::squeezed($words), self::squeezed($this->accountNumber));
    }

    /** Letters and digits only, in lower case. */
    public static function squeezed(#[SensitiveParameter] string $words): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) Normalizer::normalize($words, Normalizer::NFKC)));
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'bank_name' => $this->bankName,
            'account_name' => $this->accountName,
            'account_number' => $this->accountNumber,
            'swift' => $this->swift,
            'bank_address' => $this->bankAddress,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['bank_details' => 'hidden'];
    }
}
