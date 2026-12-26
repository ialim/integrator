<?php

use App\Modules\Pricing\Actions\InvalidRateDetails;
use App\Modules\Pricing\Actions\Naira;
use App\Modules\Pricing\Actions\OverridePlatformRate;
use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\RateMove;
use App\Modules\Pricing\Actions\RateRefusal;
use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Pricing\Queries\PlatformRateLine;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    // 10:00 am on Saturday 26 December in Lagos.
    app(Clock::class)->set('2026-12-26T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
});

afterEach(fn () => app(Clock::class)->reset());

function setRate(StaffMember $actor, string $rate, string $reason = 'The bank moved', bool $confirmed = false): void
{
    app(SetPlatformRate::class)->handle($actor, $rate, 'Our bank, 8:40 am', '6.00', $reason, $confirmed);
}

/** Overrides the 10% check, having seen the rate in force. */
function overrideTo(StaffMember $actor, string $rate, string $reason = 'Checked'): PlatformRateInForce
{
    return app(OverridePlatformRate::class)->handle($actor, $rate, 'Central bank notice', '0', $reason, (string) app(PlatformRates::class)->inForce()?->versionId);
}

/** Sets the first rate $days ago, so the day begins with it. */
function rateFromBefore(StaffMember $actor, string $rate, string $ago = '2026-12-23T09:00:00Z'): void
{
    $now = app(Clock::class)->now();
    app(Clock::class)->set($ago);
    setRate($actor, $rate, 'The first rate', confirmed: true);
    app(Clock::class)->set($now);
}

function rateInForce(): ?string
{
    return app(PlatformRates::class)->inForce()?->rate;
}

/** Runs $change and returns the refusal it must end in. */
function rateRefusal(Closure $change): RateChangeRefused
{
    $before = [DB::table('platform_rate_versions')->count(), DB::table('platform_rate_reconfirmations')->count(), DB::table('audit_entries')->count()];

    try {
        $change();
    } catch (RateChangeRefused $e) {
        expect([DB::table('platform_rate_versions')->count(), DB::table('platform_rate_reconfirmations')->count(), DB::table('audit_entries')->count()])->toBe($before);

        return $e;
    }

    throw new LogicException('The change was not refused.');
}

it('saves a small change at once, with the old rate, source, spread, reason, who and when, and audits it', function () {
    rateFromBefore($this->admin, '1,350.00');

    $rate = app(SetPlatformRate::class)->handle($this->finance, '1,368.00', ' Our bank, 8:40 am ', '₦6.00', 'The bank moved');
    $row = DB::table('platform_rate_versions')->where('id', $rate->versionId)->first();
    $entry = app(AuditTrail::class)->latestFor('platform_rates', DB::table('platform_rates')->value('id'));

    expect($rate->words())->toBe('₦1,368.00 to the dollar')
        ->and($rate->rate)->toBe('1368.0000')
        ->and($rate->version)->toBe(2)
        ->and((array) $row)->toMatchArray([
            'previous_rate' => '1350.0000', 'rate' => '1368.0000', 'source' => 'Our bank, 8:40 am', 'spread' => '6.0000',
            'reason' => 'The bank moved', 'is_override' => false, 'set_by' => $this->finance->id,
        ])
        ->and($entry?->action)->toBe('pricing.platform_rate_set')
        ->and($entry?->actorId)->toBe($this->finance->id)
        ->and($entry?->changes)->toEqual([
            'rate' => ['from' => '1350.00', 'to' => '1368.00'], 'source' => 'Our bank, 8:40 am', 'spread' => '6.00', 'reason' => 'The bank moved',
        ]);

    $line = app(PlatformRates::class)->history(10)[0];

    expect($line->change)->toBe('+₦18.00, +1.33%')
        ->and($line->what)->toBe('Changed')
        ->and($line->secondPerson)->toBe('Not needed')
        ->and($line->who)->toBe('Ngozi A.')
        ->and($line->when)->toBe('Sat 26 Dec, 10:00 am')
        ->and($line->spread)->toBe('₦6.00')
        ->and($line->reason)->toBe('The bank moved');
});

it('holds each limit exactly, up and down', function (string $to, ?RateRefusal $refused) {
    rateFromBefore($this->admin, '1,000.00');

    if ($refused === null) {
        setRate($this->finance, $to);
        expect(rateInForce())->toBe($to.'00');

        return;
    }

    // For Finance and Admin alike.
    foreach ([$this->finance, $this->admin] as $actor) {
        expect(rateRefusal(fn () => setRate($actor, $to))->why)->toBe($refused);
    }

    expect(rateInForce())->toBe('1000.0000');
})->with([
    'just under 3% up' => ['1029.99', null],
    'exactly 3% up' => ['1030.00', null],
    'just over 3% up' => ['1030.01', RateRefusal::NeedsSecondPerson],
    'just under 10% up' => ['1099.99', RateRefusal::NeedsSecondPerson],
    'exactly 10% up' => ['1100.00', RateRefusal::NeedsSecondPerson],
    'just over 10% up' => ['1100.01', RateRefusal::ProbableTypingError],
    'just under 3% down' => ['970.01', null],
    'exactly 3% down' => ['970.00', null],
    'just over 3% down' => ['969.99', RateRefusal::NeedsSecondPerson],
    'just under 10% down' => ['900.01', RateRefusal::NeedsSecondPerson],
    'exactly 10% down' => ['900.00', RateRefusal::NeedsSecondPerson],
    'just over 10% down' => ['899.99', RateRefusal::ProbableTypingError],
]);

it('says why in words: a second person, or a probable typing error naming Admin', function () {
    rateFromBefore($this->admin, '1,368.00');

    expect(rateRefusal(fn () => setRate($this->finance, '1,414.50'))->getMessage())
        ->toBe('Nothing was changed: ₦1,414.50 is 3.4% above ₦1,368.00, the rate in force. Above 3% a second person is needed.')
        ->and(rateRefusal(fn () => setRate($this->finance, '13,680.00'))->getMessage())
        ->toBe('Nothing was changed: ₦13,680.00 is 900% above ₦1,368.00, the rate in force. Above 10% is refused as a probable typing error. If the figure is right, an Admin can override this with a reason.')
        ->and(rateRefusal(fn () => setRate($this->finance, '1,409.05'))->getMessage())->toContain('is just over 3% above ₦1,368.00');
});

it('counts the day\'s changes together, up and down', function (string $first, string $second, string $words) {
    rateFromBefore($this->admin, '1,000.00');
    setRate($this->finance, $first);

    $refused = rateRefusal(fn () => setRate($this->admin, $second));

    expect($refused->why)->toBe(RateRefusal::NeedsSecondPerson)
        ->and($refused->getMessage())->toBe("Nothing was changed: {$words}, the rate the day began with. That is the day's total: every change made today counts. Above 3% a second person is needed.")
        ->and(rateInForce())->toBe($first.'.0000');
})->with([
    ['1029', '1058', '₦1,058.00 is 5.8% above ₦1,000.00'],
    ['971', '942', '₦942.00 is 5.8% below ₦1,000.00'],
]);

it('refuses the day\'s total above 10% as a probable typing error, and lets the rate come back', function () {
    rateFromBefore($this->admin, '1,000.00');
    setRate($this->finance, '1,030');

    expect(rateRefusal(fn () => setRate($this->finance, '1,100.01'))->why)->toBe(RateRefusal::ProbableTypingError);

    setRate($this->finance, '1,000');
    expect(rateInForce())->toBe('1000.0000');
});

it('still checks against the rate in force when the day\'s total is small', function () {
    rateFromBefore($this->admin, '1,000.00');
    setRate($this->finance, '970');

    // 2% above the day's first, but 5.2% above the rate in force.
    expect(rateRefusal(fn () => setRate($this->finance, '1,020'))->getMessage())->toContain('₦1,020.00 is 5.15% above ₦970.00, the rate in force.');
});

it('begins the day at midnight in Lagos, 11 pm UTC', function () {
    app(Clock::class)->set('2026-12-20T09:00:00Z');
    setRate($this->admin, '1,000.00', confirmed: true);

    // 11:59:59 pm on Saturday in Lagos.
    app(Clock::class)->set('2026-12-26T22:59:59Z');
    setRate($this->finance, '1,029');
    expect(rateRefusal(fn () => setRate($this->finance, '1,058'))->why)->toBe(RateRefusal::NeedsSecondPerson)
        ->and(app(PlatformRates::class)->inForce()?->isConfirmedToday)->toBeTrue();

    // Midnight: Sunday began with 1,029, and is not confirmed yet.
    app(Clock::class)->set('2026-12-26T23:00:00Z');
    expect(app(PlatformRates::class)->inForce()?->isConfirmedToday)->toBeFalse();
    setRate($this->finance, '1,058');
    expect(rateInForce())->toBe('1058.0000');
});

it('compares only the rate in force on a day that began with none', function () {
    setRate($this->finance, '1,000', confirmed: true);
    setRate($this->finance, '1,029');
    setRate($this->finance, '1,058');
    expect(rateInForce())->toBe('1058.0000')
        ->and(rateRefusal(fn () => setRate($this->finance, '1,100'))->why)->toBe(RateRefusal::NeedsSecondPerson);
});

it('lets an Admin override the 10% check with a reason, marked in the history and the audit trail', function () {
    rateFromBefore($this->admin, '1,368.00');
    $rate = overrideTo($this->admin, '13,680.00', 'The naira was re-based');
    $entry = app(AuditTrail::class)->latestFor('platform_rates', DB::table('platform_rates')->value('id'));
    $line = app(PlatformRates::class)->history(1)[0];

    expect($rate->rate)->toBe('13680.0000')
        ->and($line->what)->toBe('Changed by override')
        ->and($line->secondPerson)->toBe("None: an Admin's override")
        ->and($line->change)->toBe('+₦12,312.00, +900%')
        ->and($entry?->action)->toBe('pricing.platform_rate_overridden')
        ->and($entry?->changes)->toMatchArray(['override' => true, 'reason' => 'The naira was re-based']);

    // The overridden rate takes the place of the day's first.
    setRate($this->finance, '13,900');
    expect(rateInForce())->toBe('13900.0000')
        ->and(rateRefusal(fn () => setRate($this->finance, '14,200'))->getMessage())->toContain("above ₦13,680.00, the rate set by today's override.");
});

it('begins the day after an override with the last rate, not the override', function () {
    rateFromBefore($this->admin, '1,368.00');
    overrideTo($this->admin, '13,680');
    setRate($this->finance, '13,900');

    // 2.9% above 13,900, but 4.5% above the override.
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    setRate($this->finance, '14,300');
    expect(rateInForce())->toBe('14300.0000');
});

it('counts the day from its last override when there are two', function () {
    rateFromBefore($this->admin, '1,368.00');
    overrideTo($this->admin, '13,680');
    overrideTo($this->admin, '1,368');

    setRate($this->finance, '1,380');
    expect(rateInForce())->toBe('1380.0000');
});

it('refuses an override when the rate is not the one the Admin was shown', function () {
    rateFromBefore($this->admin, '1,350.00');
    $seen = rateRefusal(fn () => setRate($this->admin, '13,680'))->check?->versionId;
    expect($seen)->toBe(app(PlatformRates::class)->inForce()?->versionId);
    setRate($this->finance, '1,368.00');

    $refused = rateRefusal(fn () => app(OverridePlatformRate::class)->handle($this->admin, '13,680', 'Our bank', '0', 'Checked', (string) $seen));

    expect($refused->why)->toBe(RateRefusal::RateChangedSince)
        ->and($refused->getMessage())->toBe('Nothing was changed: the rate changed while you were confirming the override. It is now ₦1,368.00 to the dollar. Check it, then change the rate again.')
        ->and(rateInForce())->toBe('1368.0000');
});

it('needs a reason for an override, and gives no way past the second person', function () {
    rateFromBefore($this->admin, '1,000.00');
    $override = fn (string $rate, string $reason = 'Checked') => overrideTo($this->admin, $rate, $reason);

    try {
        $override('2,000', ' ');
        $this->fail('An override without a reason was saved.');
    } catch (InvalidRateDetails $e) {
        expect(array_keys($e->errors))->toBe(['reason']);
    }

    expect(rateRefusal(fn () => $override('1,100'))->why)->toBe(RateRefusal::NeedsSecondPerson)
        ->and(rateRefusal(fn () => $override('1,030'))->why)->toBe(RateRefusal::NoOverrideNeeded)
        ->and(rateInForce())->toBe('1000.0000');
});

it('saves the first rate only once confirmed', function () {
    expect(app(PlatformRates::class)->inForce())->toBeNull()
        ->and(rateRefusal(fn () => setRate($this->finance, '1,368.00'))->why)->toBe(RateRefusal::FirstRateNotConfirmed)
        ->and(rateRefusal(fn () => overrideTo($this->admin, '1,368'))->why)->toBe(RateRefusal::NoRateYet);

    setRate($this->finance, '1,368.00', confirmed: true);
    $line = app(PlatformRates::class)->history(10)[0];

    expect(app(PlatformRates::class)->inForce()?->words())->toBe('₦1,368.00 to the dollar')
        ->and($line->what)->toBe('First rate')
        ->and($line->change)->toBe('None before it');

    // A second "first rate", confirmed on a page opened before, is judged against this one.
    expect(rateRefusal(fn () => setRate($this->admin, '13,680.00', confirmed: true))->why)->toBe(RateRefusal::ProbableTypingError);
});

it('refuses every bad value at once, in the form\'s order, and saves nothing', function () {
    rateFromBefore($this->admin, '1,368.00');

    try {
        app(SetPlatformRate::class)->handle($this->finance, 'abc', '  ', '-1', '');
        $this->fail('Bad values were saved.');
    } catch (InvalidRateDetails $e) {
        expect(array_keys($e->errors))->toBe(['rate', 'source', 'spread', 'reason'])
            ->and($e->errors['rate'])->toBe('Enter the rate in naira to one US dollar, like 1,368.00.')
            ->and($e->errors['spread'])->toBe('A spread cannot be below zero.');
    }

    expect(DB::table('platform_rate_versions')->count())->toBe(1);
});

it('refuses a rate or a spread it cannot take, in words', function (string $field, string $typed, string $words) {
    rateFromBefore($this->admin, '1,368.00');
    $typedFields = ['rate' => '1,370', 'spread' => '6', $field => $typed];

    try {
        app(SetPlatformRate::class)->handle($this->finance, $typedFields['rate'], 'Our bank', $typedFields['spread'], 'Testing');
        $this->fail("{$typed} was saved.");
    } catch (InvalidRateDetails $e) {
        expect(array_keys($e->errors))->toBe([$field])->and($e->errors[$field])->toContain($words);
    }
})->with([
    ['rate', '0', 'must be above zero'],
    ['rate', '0.00', 'must be above zero'],
    ['rate', '-1368', 'must be above zero'],
    ['rate', '', 'Enter the rate'],
    ['rate', '1 368', 'Enter the rate'],
    ['rate', '1368,00', 'Enter the rate'],
    ['rate', '1.368,00', 'Enter the rate'],
    ['rate', '1e3', 'Enter the rate'],
    ['rate', '1368.001', 'at most 2 decimal places'],
    ['rate', '1368.000', 'at most 2 decimal places'],
    ['rate', '100000000', 'must be under ₦100,000,000.00'],
    ['spread', '', 'Enter 0 when there is none'],
    ['spread', 'six', 'Enter the spread'],
    ['spread', '-0.01', 'cannot be below zero'],
    ['spread', '6.005', 'at most 2 decimal places'],
]);

it('refuses a source longer than its column', function () {
    expect(fn () => app(SetPlatformRate::class)->handle($this->finance, '1,368', str_repeat('é', 201), '0', 'Testing', true))
        ->toThrow(InvalidRateDetails::class, 'at most 200 characters');

    app(SetPlatformRate::class)->handle($this->finance, '1,368', str_repeat('é', 200), '0', 'Testing', true);
    expect(rateInForce())->toBe('1368.0000');
});

it('reads typed naira exactly', function (string $typed, int $kobo, string $stored) {
    expect(Naira::rate($typed, 'rate'))->toBe($kobo)->and(Naira::stored($kobo))->toBe($stored)->and(Naira::kobo($stored))->toBe($kobo);
})->with([
    ['1368', 136800, '1368.0000'],
    ["\u{00A0}₦ 1,368.5 ", 136850, '1368.5000'],
    ['0.01', 1, '0.0100'],
    ['0007.', 700, '7.0000'],
    ['99,999,999.99', 9999999999, '99999999.9900'],
]);

it('shows the size of a move, rounded only for the reader', function (int $from, int $to, string $words) {
    expect((new RateMove($from, $to))->words())->toBe($words);
})->with([
    [135000, 136800, '+₦18.00, +1.33%'],
    [136800, 135000, "\u{2212}₦18.00, \u{2212}1.32%"],
    [136800, 136801, '+₦0.01, under 0.01%'],
    [1, 9999999999, '+₦99,999,999.98, +999,999,999,800%'],
]);

it('says a move too small to round is under 0.01%, never 0%', function (int $to, string $words) {
    expect((new RateMove(136800, $to))->sentence(3))->toBe($words);
})->with([
    [136801, '₦1,368.01 is under 0.01% above ₦1,368.00'],
    [136799, '₦1,367.99 is under 0.01% below ₦1,368.00'],
]);

it('refuses the rate already in force, pointing to Reconfirm the rate', function () {
    rateFromBefore($this->admin, '1,368.00');

    expect(fn () => setRate($this->finance, '1368'))
        ->toThrow(InvalidRateDetails::class, 'The rate is already ₦1,368.00 to the dollar. Use “Reconfirm the rate” to confirm it for the day.');
    expect(DB::table('platform_rate_versions')->count())->toBe(1);
});

it('reconfirms once a day, keeping the source and spread, and refuses a second saying who and when', function () {
    rateFromBefore($this->admin, '1,368.00', ago: '2026-12-25T09:00:00Z');
    $version = app(PlatformRates::class)->inForce()?->versionId;

    $rate = app(ReconfirmPlatformRate::class)->handle($this->finance, $version);
    $entry = app(AuditTrail::class)->latestFor('platform_rates', DB::table('platform_rates')->value('id'));
    $lines = app(PlatformRates::class)->history(10);

    expect($rate->isConfirmedToday)->toBeTrue()
        ->and($rate->versionId)->toBe($version)
        ->and($rate->confirmedWords())->toBe('Reconfirmed on Sat 26 Dec, 10:00 am by Ngozi A.')
        ->and($entry?->action)->toBe('pricing.platform_rate_reconfirmed')
        ->and($entry?->changes)->toEqual(['rate' => '1368.00', 'source' => 'Our bank, 8:40 am', 'spread' => '6.00'])
        ->and($lines[0]->secondPerson)->toBe('Not needed')
        ->and(array_map(fn (PlatformRateLine $line): array => [$line->what, $line->change, $line->reason], $lines))->toBe([
            ['Reconfirmed', 'No change', null], ['First rate', 'None before it', 'The first rate'],
        ]);

    $refused = rateRefusal(fn () => app(ReconfirmPlatformRate::class)->handle($this->admin, $version));

    expect($refused->why)->toBe(RateRefusal::AlreadyConfirmedToday)
        ->and($refused->getMessage())->toBe('Nothing more was recorded: the rate was reconfirmed today at 10:00 am by Ngozi A.');

    // The next Lagos day, it is due again.
    app(Clock::class)->set('2026-12-26T23:00:00Z');
    app(ReconfirmPlatformRate::class)->handle($this->admin, $version);
    expect(DB::table('platform_rate_reconfirmations')->pluck('lagos_day')->all())->toBe(['2026-12-26', '2026-12-27']);
});

it('reports the latest of two days\' reconfirmations', function () {
    rateFromBefore($this->admin, '1,368.00');
    $version = app(PlatformRates::class)->inForce()?->versionId;
    app(ReconfirmPlatformRate::class)->handle($this->finance, $version);
    app(Clock::class)->set('2026-12-27T10:00:00Z');
    app(ReconfirmPlatformRate::class)->handle($this->admin, $version);

    $rate = app(PlatformRates::class)->inForce();

    expect($rate?->confirmedWords())->toBe('Reconfirmed on Sun 27 Dec, 11:00 am by Ada F.')
        ->and($rate?->isConfirmedToday)->toBeTrue()
        ->and(rateRefusal(fn () => app(ReconfirmPlatformRate::class)->handle($this->finance, $version))->why)->toBe(RateRefusal::AlreadyConfirmedToday);
});

it('reports a new rate, not yesterday\'s reconfirmation of the one before', function () {
    rateFromBefore($this->admin, '1,350.00');
    app(ReconfirmPlatformRate::class)->handle($this->admin, app(PlatformRates::class)->inForce()?->versionId);
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    setRate($this->finance, '1,368.00');

    $rate = app(PlatformRates::class)->inForce();

    expect($rate?->confirmedWords())->toBe('Set on Sun 27 Dec, 10:00 am by Ngozi A.')
        ->and($rate?->isConfirmedToday)->toBeTrue()
        ->and(rateRefusal(fn () => app(ReconfirmPlatformRate::class)->handle($this->admin, $rate?->versionId))->why)->toBe(RateRefusal::AlreadyConfirmedToday);
});

it('counts setting the rate as the day\'s reconfirmation', function () {
    rateFromBefore($this->admin, '1,350.00');
    setRate($this->finance, '1,368.00');

    expect(rateRefusal(fn () => app(ReconfirmPlatformRate::class)->handle($this->admin, app(PlatformRates::class)->inForce()?->versionId))->getMessage())
        ->toBe('Nothing more was recorded: the rate was set today at 10:00 am by Ngozi A., which counts as today\'s reconfirmation.');
});

it('reconfirms nothing when no rate is set, or when the rate is not the one the person was shown', function () {
    expect(rateRefusal(fn () => app(ReconfirmPlatformRate::class)->handle($this->finance, null))->why)->toBe(RateRefusal::NoRateYet);

    rateFromBefore($this->admin, '1,350.00', ago: '2026-12-24T09:00:00Z');
    $seen = app(PlatformRates::class)->inForce()?->versionId;
    app(Clock::class)->set('2026-12-25T09:00:00Z');
    setRate($this->admin, '1,368.00');
    app(Clock::class)->set('2026-12-26T09:00:00Z');

    $refused = rateRefusal(fn () => app(ReconfirmPlatformRate::class)->handle($this->finance, $seen));
    expect($refused->why)->toBe(RateRefusal::RateChangedSince)
        ->and($refused->getMessage())->toContain('It is now ₦1,368.00 to the dollar.');
});

it('refuses each role what it may not do, naming who can', function () {
    rateFromBefore($this->admin, '1,000.00');
    $operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Obi');
    $version = app(PlatformRates::class)->inForce()?->versionId;

    expect(fn () => setRate($operations, '1,010'))
        ->toThrow(CapabilityRefused::class, 'Nothing was changed: setting and reconfirming the Platform Rate is for Finance staff and Admins.')
        ->and(fn () => app(ReconfirmPlatformRate::class)->handle($operations, $version))->toThrow(CapabilityRefused::class, 'is for Finance staff and Admins');

    foreach ([$operations, $this->finance] as $member) {
        expect(fn () => overrideTo($member, '2,000'))
            ->toThrow(CapabilityRefused::class, 'Nothing was changed: overriding the 10% check on the Platform Rate is for Admins. Ask Ada Founder.');
    }

    expect(rateInForce())->toBe('1000.0000')->and(DB::table('platform_rate_reconfirmations')->count())->toBe(0);
});

it('refuses UPDATE, DELETE and TRUNCATE on the history in the database', function (string $statement) {
    rateFromBefore($this->admin, '1,368.00');
    app(ReconfirmPlatformRate::class)->handle($this->finance, app(PlatformRates::class)->inForce()?->versionId);

    expect(fn () => DB::transaction(fn () => DB::statement($statement)))->toThrow(QueryException::class, 'The Platform Rate history is insert-only');
})->with([
    'UPDATE platform_rate_versions SET rate = 1',
    'DELETE FROM platform_rate_versions',
    'TRUNCATE platform_rate_versions CASCADE',
    'UPDATE platform_rate_reconfirmations SET lagos_day = lagos_day',
    'DELETE FROM platform_rate_reconfirmations',
    'TRUNCATE platform_rate_reconfirmations',
]);

it('holds the rate\'s rules in the database too', function (array $wrong, string $check) {
    rateFromBefore($this->admin, '1,368.00');
    $row = [...(array) DB::table('platform_rate_versions')->first(), 'id' => '019b5a00-0000-7000-8000-000000000001', 'version' => 2, 'previous_rate' => '1368', 'rate' => '1370'];

    expect(fn () => DB::transaction(fn () => DB::table('platform_rate_versions')->insert([...$row, ...$wrong])))->toThrow(QueryException::class, $check);
})->with([
    [['rate' => '0'], 'platform_rate_versions_rate_check'],
    [['rate' => '1370.001'], 'platform_rate_versions_rate_check'],
    [['rate' => '1368'], 'platform_rate_versions_previous_rate_check'],
    [['spread' => '-1'], 'platform_rate_versions_spread_check'],
    [['reason' => ' '], 'platform_rate_versions_reason_check'],
    [['source' => ''], 'platform_rate_versions_source_check'],
    [['previous_rate' => null], 'platform_rate_versions_version_check'],
    [['version' => 1, 'previous_rate' => null], 'platform_rate_versions_version_unique'],
]);

it('keeps one parent row and one reconfirmation a day in the database', function () {
    rateFromBefore($this->admin, '1,368.00');
    app(ReconfirmPlatformRate::class)->handle($this->finance, app(PlatformRates::class)->inForce()?->versionId);
    $again = [...(array) DB::table('platform_rate_reconfirmations')->first(), 'id' => '019b5a00-0000-7000-8000-000000000001'];

    expect(fn () => DB::transaction(fn () => DB::table('platform_rate_reconfirmations')->insert($again)))->toThrow(QueryException::class, 'lagos_day_unique')
        ->and(fn () => DB::transaction(fn () => DB::table('platform_rate_reconfirmations')->insert([...$again, 'lagos_day' => '2026-12-25'])))->toThrow(QueryException::class, 'lagos_day_check')
        ->and(fn () => DB::transaction(fn () => DB::table('platform_rates')->insert(['id' => '019b5a00-0000-7000-8000-000000000001'])))->toThrow(QueryException::class, 'is_only_row');
});

it('says the rate\'s age in words', function (string $now, string $words) {
    rateFromBefore($this->admin, '1,368.00', ago: '2026-12-26T09:00:00Z');
    app(Clock::class)->set($now);

    expect(app(PlatformRates::class)->inForce()?->ageWords())->toBe($words);
})->with([
    ['2026-12-26T09:00:00Z', 'Under 1 min old'],
    ['2026-12-26T12:12:00Z', '3 h 12 min old'],
    ['2026-12-28T08:59:59Z', '47 h 59 min old'],
    ['2026-12-28T09:00:00Z', '2 days old'],
]);
