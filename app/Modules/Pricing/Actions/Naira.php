<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Shared\Formats\Format;

/**
 * A naira figure of the Platform Rate, the rate itself or its spread: typed
 * with at most 2 decimals, stored as numeric(12,4), and reckoned in whole
 * kobo, so no float ever touches it. Reads what a person typed ("1368",
 * "1,368.00", "₦1,368.00").
 */
final class Naira
{
    /** The most whole digits numeric(12,4) holds. */
    private const WHOLE_DIGITS = 8;

    /**
     * The typed rate in kobo, above zero.
     *
     * @throws InvalidPricingInput
     */
    public static function rate(string $typed, string $field): int
    {
        $kobo = self::read($typed, $field, 'Enter the rate in naira to one US dollar, like 1,368.00.', 'A rate');

        return $kobo > 0 ? $kobo : throw new InvalidPricingInput($field, 'A rate must be above zero.');
    }

    /**
     * The typed spread in kobo, zero or more.
     *
     * @throws InvalidPricingInput
     */
    public static function spread(string $typed, string $field): int
    {
        $kobo = self::read($typed, $field, 'Enter the spread in naira, like 6.00. Enter 0 when there is none.', 'A spread');

        return $kobo >= 0 ? $kobo : throw new InvalidPricingInput($field, 'A spread cannot be below zero.');
    }

    /** 136800 kobo as stored: "1368.0000". */
    public static function stored(int $kobo): string
    {
        return self::plain($kobo).'00';
    }

    /** "1368.0000" in kobo: 136800. A database check holds it to 2 decimals. */
    public static function kobo(string $stored): int
    {
        [$whole, $fraction] = array_pad(explode('.', $stored, 2), 2, '');

        return (int) ($whole.substr(str_pad($fraction, 2, '0'), 0, 2));
    }

    /** 136800 kobo reads "1368.00", for the audit trail. */
    public static function plain(int $kobo): string
    {
        return intdiv($kobo, 100).'.'.str_pad((string) ($kobo % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "₦1,368.00". */
    public static function words(int $kobo): string
    {
        return Format::money($kobo);
    }

    /** Whole kobo, below zero when a minus was typed before a figure that is not zero. */
    private static function read(string $typed, string $field, string $prompt, string $subject): int
    {
        // Only the outer whitespace goes: "1 368" is not 1368.
        $value = (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $typed);
        $value = (string) preg_replace('/^₦\s*/u', '', $value);

        // Commas only as thousands separators: "1,368.00", never "1368,00".
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d*)?$/D', $value) === 1) {
            $value = str_replace(',', '', $value);
        }

        if (preg_match('/^(-?)(\d+)(?:\.(\d*))?$/D', $value, $part) !== 1) {
            throw new InvalidPricingInput($field, $prompt);
        }

        $whole = ltrim($part[2], '0');
        $fraction = $part[3] ?? '';

        if (strlen($fraction) > 2) {
            throw new InvalidPricingInput($field, "{$subject} has at most 2 decimal places, like 1,368.25.");
        }

        if (strlen($whole) > self::WHOLE_DIGITS) {
            throw new InvalidPricingInput($field, "{$subject} must be under ₦100,000,000.00.");
        }

        $kobo = (int) ($whole.str_pad($fraction, 2, '0'));

        return $part[1] === '-' ? -$kobo : $kobo;
    }
}
