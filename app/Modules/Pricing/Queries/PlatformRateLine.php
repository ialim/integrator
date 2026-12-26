<?php

namespace App\Modules\Pricing\Queries;

/**
 * One line of the Platform Rate's history, in words: a rate that was set, or
 * a day's reconfirmation. `versionId` names the rate the line is about.
 */
final class PlatformRateLine
{
    public function __construct(
        public readonly string $id,
        public readonly string $versionId,
        /** "Sat 26 Dec, 8:55 am" */
        public readonly string $when,
        public readonly string $who,
        /** "Reconfirmed", "First rate", "Changed", "Changed by override" */
        public readonly string $what,
        /** "₦1,368.00" */
        public readonly string $rate,
        /** "+₦18.00, +1.33%", "No change" */
        public readonly string $change,
        /** "Tolu K.", "Not needed", "None: an Admin's override" */
        public readonly string $secondPerson,
        public readonly string $source,
        /** "₦6.00" */
        public readonly string $spread,
        /** Null for a reconfirmation, which asks for none. */
        public readonly ?string $reason,
    ) {}
}
