<?php

namespace App\Modules\Pricing\Queries;

use App\Modules\Pricing\Actions\Naira;
use App\Modules\Pricing\Actions\RateMove;
use App\Modules\Pricing\Models\PlatformRate;
use App\Modules\Pricing\Models\PlatformRateReconfirmation;
use App\Modules\Pricing\Models\PlatformRateVersion;
use App\Modules\Shared\Audit\ActorNames;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use Carbon\CarbonImmutable;

/**
 * Reads the Platform Rate (FR-20): the version in force, and the history of
 * every rate set and every reconfirmation. Staff only: no Integrator surface
 * shows it. Read-only.
 */
final class PlatformRates
{
    public function __construct(private readonly Clock $clock, private readonly ActorNames $names) {}

    /** The instant the Lagos calendar day of $instant began. */
    public static function startOfDay(CarbonImmutable $instant): CarbonImmutable
    {
        return $instant->setTimezone(Format::TIMEZONE)->startOfDay()->utc();
    }

    /** The instant the Lagos calendar day of $instant ends: the next midnight. */
    public static function endOfDay(CarbonImmutable $instant): CarbonImmutable
    {
        return $instant->setTimezone(Format::TIMEZONE)->addDay()->startOfDay()->utc();
    }

    /** The Lagos calendar day of $instant, "2026-12-26". */
    public static function lagosDay(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(Format::TIMEZONE)->toDateString();
    }

    /** The Platform Rate's one record, which a waiting change is about. */
    public function id(): string
    {
        return PlatformRate::query()->firstOrFail()->id;
    }

    /** Only the figure in force, as stored ("1368.0000"), which prices are worked out from; null until the first is set. */
    public function figureInForce(): ?string
    {
        return PlatformRate::query()->with('versionInForce')->first()?->versionInForce?->rate;
    }

    /** The rate in force now; null until the first one is set. */
    public function inForce(): ?PlatformRateInForce
    {
        $version = PlatformRate::query()->with('versionInForce')->first()?->versionInForce;

        if ($version === null) {
            return null;
        }

        $last = PlatformRateReconfirmation::query()->where('version_id', $version->id)->orderByDesc('lagos_day')->first();
        $at = $last->reconfirmed_at ?? $version->set_at;
        $by = $last->reconfirmed_by ?? $version->set_by;
        $approvedBy = $last === null ? $version->approved_by : null;
        $who = $this->who(array_filter([$by, $approvedBy]));
        $now = $this->clock->now();

        return new PlatformRateInForce(
            versionId: $version->id,
            version: $version->version,
            rate: $version->rate,
            source: $version->source,
            spread: $version->spread,
            setAt: $version->set_at,
            lastConfirmedAt: $at,
            lastConfirmedBy: $who[$by],
            wasReconfirmed: $last !== null,
            isConfirmedToday: self::lagosDay($at) === self::lagosDay($now),
            asOf: $now,
            approvedBy: $approvedBy === null ? null : $who[$approvedBy],
        );
    }

    /**
     * The newest $limit lines, newest first.
     *
     * @return list<PlatformRateLine>
     */
    public function history(int $limit): array
    {
        $lines = [
            ...PlatformRateVersion::query()->orderByDesc('version')->limit($limit)->get()->all(),
            ...PlatformRateReconfirmation::query()->with('version')->orderByDesc('lagos_day')->limit($limit)->get()->all(),
        ];

        // Newest first; within one second, the later version comes after the earlier one's reconfirmation.
        usort($lines, fn (PlatformRateVersion|PlatformRateReconfirmation $a, PlatformRateVersion|PlatformRateReconfirmation $b): int => self::order($b) <=> self::order($a));
        $lines = array_slice($lines, 0, $limit);

        $names = $this->who(array_filter(array_merge(...array_map(
            fn (PlatformRateVersion|PlatformRateReconfirmation $line): array => $line instanceof PlatformRateVersion ? [$line->set_by, $line->approved_by] : [$line->reconfirmed_by],
            $lines,
        ))));
        $now = $this->clock->now();

        return array_map(fn (PlatformRateVersion|PlatformRateReconfirmation $line): PlatformRateLine => $this->line($line, $names, $now), $lines);
    }

    /** How many lines the whole history has. */
    public function historyCount(): int
    {
        return PlatformRateVersion::query()->count() + PlatformRateReconfirmation::query()->count();
    }

    /**
     * @return array{int, int}
     */
    private static function order(PlatformRateVersion|PlatformRateReconfirmation $line): array
    {
        return $line instanceof PlatformRateVersion
            ? [$line->set_at->getTimestamp(), $line->version]
            : [$line->reconfirmed_at->getTimestamp(), $line->version->version];
    }

    /**
     * @param  array<string, string>  $names
     */
    private function line(PlatformRateVersion|PlatformRateReconfirmation $line, array $names, CarbonImmutable $now): PlatformRateLine
    {
        $isSet = $line instanceof PlatformRateVersion;
        $version = $isSet ? $line : $line->version;
        $previous = $version->previous_rate;

        return new PlatformRateLine(
            id: $line->id,
            versionId: $version->id,
            when: Format::dateTime($isSet ? $line->set_at : $line->reconfirmed_at, $now),
            who: $names[$isSet ? $line->set_by : $line->reconfirmed_by],
            what: match (true) {
                ! $isSet => 'Reconfirmed',
                $previous === null => 'First rate',
                $version->is_override => 'Changed by override',
                default => 'Changed',
            },
            rate: Naira::words(Naira::kobo($version->rate)),
            change: match (true) {
                ! $isSet => 'No change',
                $previous === null => 'None before it',
                default => (new RateMove(Naira::kobo($previous), Naira::kobo($version->rate)))->words(),
            },
            secondPerson: match (true) {
                ! $isSet => 'Not needed',
                $version->approved_by !== null => $names[$version->approved_by],
                $version->is_override => "None: an Admin's override",
                default => 'Not needed',
            },
            source: $version->source,
            spread: Naira::words(Naira::kobo($version->spread)),
            reason: $isSet ? $version->reason : null,
        );
    }

    /**
     * "Ngozi A." for each id.
     *
     * @param  array<string>  $ids
     * @return array<string, string>
     */
    private function who(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $names = $this->names->namesOf($ids);
        $who = [];

        foreach ($ids as $id) {
            $who[$id] = isset($names[$id]) ? Format::person($names[$id], 'console') : 'a staff member';
        }

        return $who;
    }
}
