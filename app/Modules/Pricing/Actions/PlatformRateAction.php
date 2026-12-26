<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Locks\LockPlatformRate;
use App\Modules\Pricing\Models\PlatformRate;
use App\Modules\Pricing\Models\PlatformRateVersion;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use App\Modules\Staff\Actions\LapseApproval;
use App\Modules\Staff\Locks\LockPendingApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * What the Platform Rate Actions share: the lock on the rate's one row,
 * reading the typed figures with every refusal at once, the size of a change
 * against the rate in force and the day's first, and adding a version, which
 * lapses any change still waiting for a second person.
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

    /** Any change of the rate that waits for a second person, locked; call it after lockRate(), before a rate or a request is added. */
    protected function lockWaitingRequest(PlatformRate $row): void
    {
        app(LockPendingApproval::class)->waitingAbout(PlatformRateChange::KIND, $row->id);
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

        [$dayBeganAt, $dayStart] = $this->dayBeganAt();

        return new RateCheck($inForce->versionId, $inForce->kobo(), $dayBeganAt, $to, $dayStart);
    }

    /**
     * @throws RateChangeRefused above 10%
     */
    protected function refuseTypingError(RateCheck $check): void
    {
        if ($check->isProbableTypingError()) {
            throw new RateChangeRefused(RateRefusal::ProbableTypingError, "Nothing was changed: {$check->words()} Above ".RateCheck::TYPING_ERROR_ABOVE.'% is refused as a probable typing error. If the figure is right, an Admin can override this with a reason.', $check);
        }
    }

    /**
     * Adds the next version, puts it in force and audits it. A change that
     * waits for a second person was asked against the old rate, so it lapses.
     *
     * @param  array{rate: int, source: string, spread: int, reason: string}  $details
     * @param  string|null  $askedBy  who asked, when $actor is the second person approving it
     */
    protected function putInForce(Model $actor, PlatformRate $row, ?PlatformRateInForce $was, array $details, bool $isOverride, string $auditAction, ?string $askedBy = null): PlatformRateInForce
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
            'set_by' => $askedBy ?? (string) $actor->getKey(),
            'approved_by' => $askedBy === null ? null : (string) $actor->getKey(),
            'set_at' => $this->clock->now(),
        ])->save();
        $row->forceFill(['version_in_force_id' => $version->id])->save();

        $this->audit(Actor::staff((string) $actor->getKey()), $auditAction, $row, [
            'rate' => ['from' => $was === null ? null : Naira::plain($was->kobo()), 'to' => Naira::plain($details['rate'])],
            'source' => $details['source'],
            'spread' => Naira::plain($details['spread']),
            ...($isOverride ? ['override' => true] : []),
            ...($askedBy === null ? [] : ['asked_by' => $askedBy]),
            'reason' => $details['reason'],
        ]);
        app(LapseApproval::class)->handle($actor, PlatformRateChange::KIND, $row->id, 'Another rate went in force: '.Format::rate($details['rate']).'.');

        return $this->rates->inForce() ?? throw new LogicException('The Platform Rate just set is not in force.');
    }

    /**
     * The rate today's changes are counted from, and which rate that is:
     * today's last override or approved change, or else the rate the Lagos
     * day began with; null when it began with none.
     *
     * @return array{?int, DayStart}
     */
    private function dayBeganAt(): array
    {
        $midnight = PlatformRates::startOfDay($this->clock->now());
        $agreed = PlatformRateVersion::query()
            ->where(fn (Builder $query) => $query->where('is_override', true)->orWhereNotNull('approved_by'))
            ->where('set_at', '>=', $midnight)->orderByDesc('version')->first();

        if ($agreed !== null) {
            return [Naira::kobo($agreed->rate), $agreed->is_override ? DayStart::Override : DayStart::Approval];
        }

        $first = PlatformRateVersion::query()->where('set_at', '<', $midnight)->orderByDesc('version')->value('rate');

        return [$first === null ? null : Naira::kobo((string) $first), DayStart::RateBefore];
    }

    private static function trimmed(string $typed): string
    {
        return (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $typed);
    }
}
