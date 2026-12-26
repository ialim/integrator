<?php

namespace App\Modules\Pricing\Actions;

/** Which rate a day's changes are counted from (FR-20). */
enum DayStart
{
    /** The rate in force when the Lagos day began. */
    case RateBefore;

    /** Today's last override, which took its place. */
    case Override;

    /** The last rate a second person approved today, which took its place. */
    case Approval;

    /** "the rate the day began with. That is the day's total: every change made today counts." */
    public function words(): string
    {
        return match ($this) {
            self::RateBefore => "the rate the day began with. That is the day's total: every change made today counts.",
            self::Override => "the rate set by today's override. That is the day's total: every change since then counts.",
            self::Approval => "the rate a second person approved today. That is the day's total: every change since then counts.",
        };
    }
}
