<?php

namespace App\Modules\Pricing\Queries;

use App\Modules\Pricing\Actions\Naira;
use App\Modules\Shared\Formats\Format;
use Carbon\CarbonImmutable;

/**
 * The Platform Rate in force: naira to one US dollar as stored
 * ("1368.0000"), the version it is, which a price names, and when it was last
 * confirmed, by being set or reconfirmed, as read at `asOf`.
 */
final class PlatformRateInForce
{
    public function __construct(
        public readonly string $versionId,
        public readonly int $version,
        public readonly string $rate,
        public readonly string $source,
        public readonly string $spread,
        public readonly CarbonImmutable $setAt,
        public readonly CarbonImmutable $lastConfirmedAt,
        public readonly string $lastConfirmedBy,
        public readonly bool $wasReconfirmed,
        public readonly bool $isConfirmedToday,
        public readonly CarbonImmutable $asOf,
        /** The second person, when the last confirmation was a change they approved. */
        public readonly ?string $approvedBy = null,
    ) {}

    public function kobo(): int
    {
        return Naira::kobo($this->rate);
    }

    /** "₦1,368.00 to the dollar". */
    public function words(): string
    {
        return Format::rate($this->kobo());
    }

    /** "₦6.00". */
    public function spreadWords(): string
    {
        return Naira::words(Naira::kobo($this->spread));
    }

    /** "Reconfirmed on Fri 25 Dec, 8:55 am by Ngozi A." */
    public function confirmedWords(): string
    {
        $what = $this->wasReconfirmed ? 'Reconfirmed' : 'Set';

        return "{$what} on ".Format::dateTime($this->lastConfirmedAt, $this->asOf)." by {$this->confirmedBy()}";
    }

    /** "the rate was reconfirmed today at 8:55 am by Ngozi A." Only when it is confirmed today. */
    public function confirmedTodayWords(): string
    {
        $at = Format::time($this->lastConfirmedAt);

        return $this->wasReconfirmed
            ? "the rate was reconfirmed today at {$at} by ".rtrim($this->lastConfirmedBy, '.').'.'
            : "the rate was set today at {$at} by {$this->confirmedBy()}, which counts as today's reconfirmation.";
    }

    /** "Ngozi A.", or "Ngozi A., approved by Tolu K.". */
    private function confirmedBy(): string
    {
        return $this->lastConfirmedBy.($this->approvedBy === null ? '' : ", approved by {$this->approvedBy}");
    }

    /** "Under 1 min old", "3 h 12 min old", "2 days old": since it was last set or reconfirmed. */
    public function ageWords(): string
    {
        $seconds = max(1, $this->asOf->getTimestamp() - $this->lastConfirmedAt->getTimestamp());
        $days = intdiv($seconds, 86_400);

        return ucfirst($days >= 2 ? "{$days} days" : Format::timeLeft($seconds)).' old';
    }
}
