<?php

namespace App\Modules\Pricing\Actions;

/**
 * The size of a Platform Rate change (FR-20): the larger of its distance from
 * the rate in force and from the rate the day began with, so small steps on
 * one day add up. Up to and including 3% it is saved; above that, up to and
 * including 10%, it needs a second person; above 10% it is a probable typing
 * error, which only an Admin can override.
 */
final class RateCheck
{
    public const SECOND_PERSON_ABOVE = 3;

    public const TYPING_ERROR_ABOVE = 10;

    private readonly RateMove $move;

    private readonly bool $isDaysTotal;

    /**
     * @param  string  $versionId  the version in force it was judged against
     * @param  int|null  $dayBeganAt  null when the day began with no rate
     * @param  bool  $overriddenToday  whether that rate is today's override, which took the place of the day's first
     */
    public function __construct(public readonly string $versionId, int $inForce, ?int $dayBeganAt, int $to, private readonly bool $overriddenToday = false)
    {
        $fromInForce = new RateMove($inForce, $to);
        $onTheDay = $dayBeganAt === null ? $fromInForce : new RateMove($dayBeganAt, $to);

        $this->isDaysTotal = self::size($onTheDay) > self::size($fromInForce);
        $this->move = $this->isDaysTotal ? $onTheDay : $fromInForce;
    }

    public function needsSecondPerson(): bool
    {
        return $this->move->isAbove(self::SECOND_PERSON_ABOVE) && ! $this->isProbableTypingError();
    }

    public function isProbableTypingError(): bool
    {
        return $this->move->isAbove(self::TYPING_ERROR_ABOVE);
    }

    /** "₦1,058.00 is 5.8% above ₦1,000.00, the rate the day began with. That is the day's total: every change made today counts." */
    public function words(): string
    {
        $limit = $this->isProbableTypingError() ? self::TYPING_ERROR_ABOVE : self::SECOND_PERSON_ABOVE;

        return $this->move->sentence($limit).match (true) {
            ! $this->isDaysTotal => ', the rate in force.',
            $this->overriddenToday => ", the rate set by today's override. That is the day's total: every change since then counts.",
            default => ", the rate the day began with. That is the day's total: every change made today counts.",
        };
    }

    /**
     * What decides which of the two moves is larger: the limits it passes,
     * exactly, and then the percentage a person reads.
     *
     * @return array{bool, bool, int}
     */
    private static function size(RateMove $move): array
    {
        return [$move->isAbove(self::TYPING_ERROR_ABOVE), $move->isAbove(self::SECOND_PERSON_ABOVE), $move->basisPoints()];
    }
}
