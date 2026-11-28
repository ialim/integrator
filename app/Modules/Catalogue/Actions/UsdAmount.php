<?php

namespace App\Modules\Catalogue\Actions;

/**
 * A USD amount as Catalogue stores a Supplier Cost: numeric(14,4), above
 * zero, kept as a string so no float ever touches it. Reads what a person
 * typed ("55", "55.00", "USD 1,234.50", "$55") and writes it back in words
 * ("USD 55.00"). No arithmetic: the Money type and every formula belong to
 * Pricing (Story 2.10).
 */
final class UsdAmount
{
    /** The most whole digits numeric(14,4) holds. */
    private const WHOLE_DIGITS = 10;

    /**
     * The typed amount as stored, "55.0000".
     *
     * @throws InvalidProductDetails
     */
    public static function parse(string $typed, string $field = 'cost_usd'): string
    {
        $value = SupplierAction::trimmed($typed);
        $value = SupplierAction::trimmed((string) preg_replace('/^(USD|US\$|\$)/i', '', $value));

        // Commas only as thousands separators: "1,234.50", never "12,34".
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d*)?$/', $value) === 1) {
            $value = str_replace(',', '', $value);
        }

        if (preg_match('/^-?\d*(\.\d*)?$/', $value) === 1 && preg_match('/\d/', $value) === 1) {
            if (str_starts_with($value, '-') || preg_match('/[1-9]/', $value) !== 1) {
                throw new InvalidProductDetails($field, 'A Supplier Cost must be above zero.');
            }
        } else {
            throw new InvalidProductDetails($field, 'Enter the cost in US dollars, like 55 or 55.00.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');

        if (strlen($whole) > self::WHOLE_DIGITS) {
            throw new InvalidProductDetails($field, 'Enter a cost under USD 10,000,000,000.');
        }

        if (strlen(rtrim($fraction, '0')) > 4) {
            throw new InvalidProductDetails($field, 'Use at most four decimal places, like 55.1234.');
        }

        return $whole.'.'.str_pad(substr($fraction, 0, 4), 4, '0');
    }

    /** "55.0000" reads "USD 55.00"; "1234.5678" reads "USD 1,234.5678". */
    public static function words(string $stored): string
    {
        return 'USD '.self::plain($stored, grouped: true);
    }

    /** "55.0000" reads "55.00", for a form field; "55.1250" reads "55.125". */
    public static function plain(string $stored, bool $grouped = false): string
    {
        [$whole, $fraction] = array_pad(explode('.', $stored, 2), 2, '');
        $fraction = str_pad(rtrim($fraction, '0'), 2, '0');

        if ($grouped) {
            $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        }

        return $whole.'.'.$fraction;
    }
}
