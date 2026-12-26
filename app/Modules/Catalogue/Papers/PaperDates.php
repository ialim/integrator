<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use Carbon\CarbonImmutable;

/** A paper's dates are Lagos calendar days, compared as "2026-12-26". */
final class PaperDates
{
    /** Today in Lagos. */
    public static function current(Clock $clock): string
    {
        return $clock->now()->setTimezone(Format::TIMEZONE)->toDateString();
    }

    /**
     * "2026-12-26" as given, when it is a real day in the years 2000 to 2100;
     * null otherwise. A browser gives "0026" for a year typed as "26".
     */
    public static function read(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $part) === 1
            && $part[1] >= '2000' && $part[1] <= '2100'
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]) ? $value : null;
    }

    /** "18 Jun 2027": always with its year. */
    public static function words(CarbonImmutable $day): string
    {
        return Format::date($day, $day, inDocument: true);
    }
}
