<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Shared\Formats\Format;

/**
 * How far one Platform Rate is from another, up or down, as a share of the
 * one it is compared with. The limits are checked in whole kobo, exactly;
 * only the percentage a person reads is rounded.
 */
final class RateMove
{
    public function __construct(public readonly int $from, public readonly int $to) {}

    /** Whether the move is above $percent, up or down; exactly $percent is not. */
    public function isAbove(int $percent): bool
    {
        return abs($this->to - $this->from) * 100 > $this->from * $percent;
    }

    /** Hundredths of a percent, rounded half up, whichever way it moved. */
    public function basisPoints(): int
    {
        return intdiv(2 * abs($this->to - $this->from) * 10_000 + $this->from, 2 * $this->from);
    }

    /** "+₦18.00, +1.33%". */
    public function words(): string
    {
        return $this->sign().Format::money(abs($this->to - $this->from)).', '.$this->percentWords();
    }

    /** "+1.33%". */
    public function percentWords(): string
    {
        $points = $this->basisPoints();

        return $points === 0 ? 'under 0.01%' : $this->sign().Format::percent($points);
    }

    /**
     * "₦1,414.50 is 3.4% above ₦1,368.00". A move over $limit that rounds to
     * it reads "just over 3%".
     */
    public function sentence(int $limit): string
    {
        $points = $this->basisPoints();
        $size = match (true) {
            $points === 0 => 'under 0.01%',
            $this->isAbove($limit) && $points <= $limit * 100 => "just over {$limit}%",
            default => Format::percent($points),
        };

        return Format::money($this->to)." is {$size} ".($this->to < $this->from ? 'below' : 'above').' '.Format::money($this->from);
    }

    private function sign(): string
    {
        return $this->to < $this->from ? "\u{2212}" : '+';
    }
}
