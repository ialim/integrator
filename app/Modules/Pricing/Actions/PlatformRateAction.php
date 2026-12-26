<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Locks\LockPlatformRate;
use App\Modules\Pricing\Models\PlatformRate;
use App\Modules\Pricing\Models\PlatformRateVersion;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Contracts\Clock;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * What the Platform Rate Actions share: the lock on the rate's one row,
 * reading the typed figures with every refusal at once, the size of a change
 * against the rate in force and the day's first, and adding a version.
 */
abstract class PlatformRateAction extends PricingRuleAction
{
    public const SOURCE_MAX = 200;

    public function __construct(protected readonly Clock $clock, protected readonly PlatformRates $rates) {}

    /** The rate's one row, locked; call it after lockActor(). */
    protected function lockRate(): PlatformRate
    {
        $id = PlatformRate::query()->value('id');

        if (! is_string($id)) {
            throw new LogicException('The Platform Rate row is missing; it is inserted by the migration that creates platform_rates.');
        }

        app(LockPlatformRate::class)->handle($id);

        // Read again: another change may have finished while this one waited.
        return PlatformRate::query()->findOrFail($id);
    }

    /**
     * The typed details, in kobo and trimmed.
     *
     * @return array{rate: int, source: string, spread: int, reason: string}
     *
     * @throws InvalidRateDetails with every refusal, in the form's order
     */
    protected function details(string $rate, string $source, string $spread, string $reason): array
    {
        $errors = [];
        $koboRate = $koboSpread = 0;

        try {
            $koboRate = Naira::rate($rate, 'rate');
        } catch (InvalidPricingInput $e) {
            $errors[$e->field] = $e->getMessage();
        }

        $source = self::trimmed($source);

        if ($source === '') {
            $errors['source'] = 'Say where the rate comes from, like “Our bank\'s dollar rate at 8:40 am”.';
        } elseif (mb_strlen($source) > self::SOURCE_MAX) {
            $errors['source'] = 'Use at most '.self::SOURCE_MAX.' characters for the source.';
        }

        try {
            $koboSpread = Naira::spread($spread, 'spread');
        } catch (InvalidPricingInput $e) {
            $errors[$e->field] = $e->getMessage();
        }

        try {
            $reason = $this->reason(self::trimmed($reason));
        } catch (InvalidPricingInput $e) {
            $errors[$e->field] = $e->getMessage();
        }

        if ($errors !== []) {
            throw new InvalidRateDetails($errors);
        }

        return ['rate' => $koboRate, 'source' => $source, 'spread' => $koboSpread, 'reason' => $reason];
    }

    /**
     * How far $to is from the rate in force and from the day's first.
     *
     * @throws InvalidRateDetails when it is the rate already in force
     */
    protected function check(PlatformRateInForce $inForce, int $to): RateCheck
    {
        if ($to === $inForce->kobo()) {
            throw new InvalidRateDetails(['rate' => "The rate is already {$inForce->words()}. Use “Reconfirm the rate” to confirm it for the day."]);
        }

        [$dayBeganAt, $overridden] = $this->dayBeganAt();

        return new RateCheck($inForce->versionId, $inForce->kobo(), $dayBeganAt, $to, $overridden);
    }

    /**
     * Adds the next version, puts it in force and audits it.
     *
     * @param  array{rate: int, source: string, spread: int, reason: string}  $details
     */
    protected function putInForce(Model $actor, PlatformRate $row, ?PlatformRateInForce $was, array $details, bool $isOverride, string $auditAction): PlatformRateInForce
    {
        $version = new PlatformRateVersion;
        $version->forceFill([
            'version' => ($was->version ?? 0) + 1,
            'previous_rate' => $was?->rate,
            'rate' => Naira::stored($details['rate']),
            'source' => $details['source'],
            'spread' => Naira::stored($details['spread']),
            'reason' => $details['reason'],
            'is_override' => $isOverride,
            'set_by' => (string) $actor->getKey(),
            'set_at' => $this->clock->now(),
        ])->save();
        $row->forceFill(['version_in_force_id' => $version->id])->save();

        $this->audit(Actor::staff((string) $actor->getKey()), $auditAction, $row, [
            'rate' => ['from' => $was === null ? null : Naira::plain($was->kobo()), 'to' => Naira::plain($details['rate'])],
            'source' => $details['source'],
            'spread' => Naira::plain($details['spread']),
            ...($isOverride ? ['override' => true] : []),
            'reason' => $details['reason'],
        ]);

        return $this->rates->inForce() ?? throw new LogicException('The Platform Rate just set is not in force.');
    }

    /**
     * The rate today's changes are counted from, and whether it is an
     * override: today's last override, or else the rate the Lagos day began
     * with; null when it began with none.
     *
     * @return array{?int, bool}
     */
    private function dayBeganAt(): array
    {
        $midnight = PlatformRates::startOfDay($this->clock->now());
        $override = PlatformRateVersion::query()->where('is_override', true)->where('set_at', '>=', $midnight)->orderByDesc('version')->value('rate');

        if ($override !== null) {
            return [Naira::kobo((string) $override), true];
        }

        $first = PlatformRateVersion::query()->where('set_at', '<', $midnight)->orderByDesc('version')->value('rate');

        return [$first === null ? null : Naira::kobo((string) $first), false];
    }

    private static function trimmed(string $typed): string
    {
        return (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $typed);
    }
}
