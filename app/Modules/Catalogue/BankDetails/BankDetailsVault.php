<?php

namespace App\Modules\Catalogue\BankDetails;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use SensitiveParameter;

/**
 * The only place that seals, opens and hashes Supplier bank details (AD-27).
 * It uses the bank-details key (`services.supplier_bank_details.key`), never
 * `APP_KEY`: a missing or malformed key, or the application's own, is no key,
 * and everything here is then refused. The key is read when it is needed and
 * never kept on the object.
 *
 * What is sealed names its record and its Supplier, so a sealed value moved
 * to another row does not open there.
 */
final class BankDetailsVault
{
    private const CIPHER = 'aes-256-cbc';

    private const KEY_BYTES = 32;

    /** Labels the key derived for hashing, so that one secret is escrowed. */
    private const HASH_KEY_LABEL = 'supplier-bank-details:keyed-hash:v1';

    private const HASH_PREFIX = 'hmac-sha256:';

    /**
     * @throws BankDetailsUnreadable when there is no usable key
     */
    public function seal(#[SensitiveParameter] BankDetails $details, string $id, string $supplierId): string
    {
        return $this->encrypter()->encryptString(json_encode(['id' => $id, 'supplier_id' => $supplierId, ...$details->toArray()], JSON_THROW_ON_ERROR));
    }

    /**
     * @throws BankDetailsUnreadable when there is no usable key, or it does not open this record's details
     */
    public function open(string $sealed, string $id, string $supplierId): BankDetails
    {
        try {
            $values = json_decode($this->encrypter()->decryptString($sealed), true);
        } catch (DecryptException) {
            throw new BankDetailsUnreadable;
        }

        if (! is_array($values) || ($values['id'] ?? null) !== $id || ($values['supplier_id'] ?? null) !== $supplierId) {
            throw new BankDetailsUnreadable;
        }

        return new BankDetails(
            (string) $values['currency'],
            (string) $values['bank_name'],
            (string) $values['account_name'],
            (string) $values['account_number'],
            $values['swift'],
            $values['bank_address'],
        );
    }

    /** Whether there is a usable key here; not whether it opens what is stored. */
    public function hasUsableKey(): bool
    {
        try {
            $this->key();
        } catch (BankDetailsUnreadable) {
            return false;
        }

        return true;
    }

    /**
     * A hash only the key can make, the same for the same details: what the
     * audit trail holds in their place.
     *
     * @throws BankDetailsUnreadable when there is no usable key
     */
    public function keyedHash(#[SensitiveParameter] BankDetails $details): string
    {
        $key = hash_hmac('sha256', self::HASH_KEY_LABEL, $this->key(), true);

        return self::HASH_PREFIX.hash_hmac('sha256', json_encode($details->toArray(), JSON_THROW_ON_ERROR), $key);
    }

    private function encrypter(): Encrypter
    {
        return new Encrypter($this->key(), self::CIPHER);
    }

    /**
     * @throws BankDetailsUnreadable
     */
    private function key(): string
    {
        $key = self::decoded(config('services.supplier_bank_details.key'));

        if ($key === null || $key === self::decoded(config('app.key'))) {
            throw new BankDetailsUnreadable;
        }

        return $key;
    }

    /** The 32 bytes of a "base64:..." key; null when it is not one. */
    private static function decoded(#[SensitiveParameter] mixed $key): ?string
    {
        if (! is_string($key) || ! str_starts_with($key, 'base64:')) {
            return null;
        }

        $bytes = base64_decode(substr($key, strlen('base64:')), true);

        return $bytes !== false && strlen($bytes) === self::KEY_BYTES ? $bytes : null;
    }
}
