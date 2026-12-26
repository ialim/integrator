<?php

use App\Modules\Pricing\Actions\ApprovePlatformRateChange;
use App\Modules\Pricing\Actions\InvalidRateDetails;
use App\Modules\Pricing\Actions\OverridePlatformRate;
use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\RateRefusal;
use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Actions\RequestPlatformRateChange;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Filament\AuditWords;
use App\Modules\Shared\Queries\AuditTrail;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\NoReasonToDecline;
use App\Modules\Staff\Actions\WithdrawApproval;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(Clock::class)->set('2026-12-25T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    $this->second = StaffConsole::active($this->admin, StaffRole::Finance, 'Tolu Kay');
    app(SetPlatformRate::class)->handle($this->admin, '1,368.00', 'Our bank', '6.00', 'The first rate', true);
    // 11:16 am on Saturday 26 December in Lagos.
    app(Clock::class)->set('2026-12-26T10:16:00Z');
});

afterEach(fn () => app(Clock::class)->reset());

function requestRate(StaffMember $actor, string $rate = '1,414.50', string $reason = 'The bank moved'): Approval
{
    return app(RequestPlatformRateChange::class)->handle($actor, $rate, ' Our bank, 10:45 am ', '₦6.00', $reason, currentRateVersion());
}

function currentRateVersion(): string
{
    return (string) app(PlatformRates::class)->inForce()?->versionId;
}

function currentRate(): ?string
{
    return app(PlatformRates::class)->inForce()?->rate;
}

function smallRateChange(StaffMember $actor, string $rate): void
{
    app(SetPlatformRate::class)->handle($actor, $rate, 'Our bank', '0', 'A small move');
}

function requestNow(Approval $request): ?Approval
{
    return app(PendingApprovals::class)->find($request->id);
}

/** Runs $act, which must be refused with $refusal and write nothing, and returns the words. */
function refusedWords(string $refusal, Closure $act): string
{
    $rows = fn (): array => array_map(fn (string $table): string => (string) json_encode(DB::table($table)->orderBy('id')->get()), ['pending_approvals', 'platform_rate_requests', 'platform_rate_versions', 'audit_entries']);
    $before = $rows();

    try {
        $act();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($refusal)->and($rows())->toBe($before);

        return $e->getMessage();
    }

    throw new LogicException('It was not refused.');
}

it('asks without changing the rate, keeping who, when, the figures, the reason, the version and the expiry, audited', function () {
    $request = requestRate($this->finance);
    $row = DB::table('platform_rate_requests')->where('id', $request->changeId)->first();
    $entry = app(AuditTrail::class)->latestFor('pending_approvals', $request->id);

    expect(currentRate())->toBe('1368.0000')
        ->and(DB::table('platform_rate_versions')->count())->toBe(1)
        ->and((array) $row)->toMatchArray(['against_version_id' => currentRateVersion(), 'rate' => '1414.5000', 'source' => 'Our bank, 10:45 am', 'spread' => '6.0000'])
        ->and($request->isWaiting())->toBeTrue()
        ->and($request->requestedBy)->toBe($this->finance->id)
        ->and($request->reason)->toBe('The bank moved')
        ->and($request->requestedAt->toIso8601ZuluString())->toBe('2026-12-26T10:16:00Z')
        // The end of Saturday in Lagos.
        ->and($request->expiresAt->toIso8601ZuluString())->toBe('2026-12-26T23:00:00Z')
        ->and($entry?->action)->toBe('approvals.change_requested')
        ->and($entry?->actorId)->toBe($this->finance->id)
        ->and($entry?->changes)->toEqual(['change' => 'Platform Rate: ₦1,368.00 to ₦1,414.50', 'reason' => 'The bank moved', 'lapses' => 'at 12:00 am on Sun 27 Dec']);
});

it('ends the day it lapses at the next Lagos midnight, also between 11 pm and midnight UTC', function (string $now, string $expires) {
    expect(PlatformRates::endOfDay(app(Clock::class)->set($now) ?? app(Clock::class)->now())->toIso8601ZuluString())->toBe($expires);
})->with([
    ['2026-12-26T22:59:59Z', '2026-12-26T23:00:00Z'],
    ['2026-12-26T23:00:00Z', '2026-12-27T23:00:00Z'],
    ['2026-12-31T23:30:00Z', '2027-01-01T23:00:00Z'],
]);

it('refuses to ask outside the band, as 2.7 words it, or about a rate not seen, or with bad details', function () {
    expect(refusedWords(RateChangeRefused::class, fn () => requestRate($this->finance, '1,400.00')))
        ->toBe('Nothing was asked: ₦1,400.00 is 2.34% above ₦1,368.00, the rate in force. That needs no second person. Use “Change the rate”.')
        ->and(refusedWords(RateChangeRefused::class, fn () => requestRate($this->admin, '13,680')))
        ->toContain('Above 10% is refused as a probable typing error. If the figure is right, an Admin can override this with a reason.')
        ->and(refusedWords(InvalidRateDetails::class, fn () => requestRate($this->finance, '1,368')))->toContain('The rate is already')
        ->and(refusedWords(InvalidRateDetails::class, fn () => requestRate($this->finance, reason: ' ')))->toContain('Give a reason')
        ->and(refusedWords(RateChangeRefused::class, fn () => app(RequestPlatformRateChange::class)->handle($this->finance, '1,414.50', 'Bank', '0', 'Up', 'another')))
        ->toContain('the rate changed while you were confirming this');
});

it('takes the edges of the band: just over 3% and exactly 10%', function (string $rate) {
    expect(requestRate($this->finance, $rate)->isWaiting())->toBeTrue();
})->with(['1,409.05', '1,326.95', '1,504.80', '1,231.20']);

it('refuses a second request, saying who asked and when', function () {
    requestRate($this->finance);

    expect(refusedWords(RateChangeRefused::class, fn () => requestRate($this->admin, '1,420')))
        ->toBe('Nothing was asked: Ngozi A. already asked for a change at 11:16 am, and it still waits. Platform Rate: ₦1,368.00 to ₦1,414.50. Only one rate change waits at a time.');
});

it('puts the rate in force only when a different person approves, naming both everywhere', function (bool $byAdmin) {
    $request = requestRate($this->finance);
    app(Clock::class)->set('2026-12-26T10:40:00Z');
    $approver = $byAdmin ? $this->admin : $this->second;
    $name = $byAdmin ? 'Ada F.' : 'Tolu K.';
    $rate = app(ApprovePlatformRateChange::class)->handle($approver, $request->id, ' Matches the quote ');
    $line = app(PlatformRates::class)->history(1)[0];
    $approval = app(AuditTrail::class)->latestFor('pending_approvals', $request->id);
    $set = app(AuditTrail::class)->latestFor('platform_rates', app(PlatformRates::class)->id());

    expect($rate->rate)->toBe('1414.5000')
        ->and($rate->isConfirmedToday)->toBeTrue()
        ->and($rate->confirmedTodayWords())->toBe("the rate was set today at 11:40 am by Ngozi A., approved by {$name}, which counts as today's reconfirmation.")
        ->and([$line->who, $line->secondPerson, $line->reason, $line->source, $line->change])->toBe(['Ngozi A.', $name, 'The bank moved', 'Our bank, 10:45 am', '+₦46.50, +3.4%'])
        ->and(requestNow($request)?->outcomeWords())->toBe("Approved by {$name} at 11:40 am")
        ->and(requestNow($request)?->closingNote)->toBe('Matches the quote')
        ->and([$approval?->action, $approval?->actorId, $approval?->changes['asked_by'], $approval?->changes['note']])->toBe(['approvals.change_approved', $approver->id, $this->finance->id, 'Matches the quote'])
        ->and([$set?->action, $set?->actorId, $set?->changes['asked_by']])->toBe(['pricing.platform_rate_approved', $approver->id, $this->finance->id]);

    $words = app(AuditWords::class);
    $names = $words->staffNames([$approval]);
    expect($words->who($approval, $names))->toBe($approver->name)
        ->and($words->changes($approval, $names))->toContain('Asked by: Ngozi Ade');
})->with([true, false]);

it('refuses whoever asked, Finance or Admin, and the database refuses it too', function (bool $asAdmin) {
    $asker = $asAdmin ? $this->admin : $this->finance;
    $request = requestRate($asker);

    expect(refusedWords(TransitionRefused::class, fn () => app(ApprovePlatformRateChange::class)->handle($asker, $request->id)))
        ->toBe('Nothing was changed: you asked for this, so somebody else must decide it.')
        ->and(refusedWords(TransitionRefused::class, fn () => app(DeclineApproval::class)->handle($asker, $request->id, 'No')))
        ->toBe('Nothing was changed: you asked for this, so somebody else must decide it.')
        ->and(fn () => DB::transaction(fn () => DB::table('pending_approvals')->where('id', $request->id)->update(['status' => 'approved', 'closed_by' => $asker->id, 'closed_at' => '2026-12-26T10:20:00Z'])))
        ->toThrow(QueryException::class, 'pending_approvals_second_person_check')
        ->and(fn () => DB::transaction(fn () => DB::table('platform_rate_versions')->insert([
            'id' => '019a2b3c-4d5e-7f60-8a9b-0c1d2e3f4a5b', 'version' => 2, 'previous_rate' => '1368', 'rate' => '1414.50', 'source' => 'Bank', 'spread' => '0', 'reason' => 'Up',
            'is_override' => false, 'set_by' => $asker->id, 'approved_by' => $asker->id, 'set_at' => '2026-12-26T10:20:00Z',
        ])))->toThrow(QueryException::class, 'platform_rate_versions_approved_by_check');
})->with([false, true]);

it('declines only with a reason, which whoever asked can read, and leaves the rate', function () {
    $request = requestRate($this->finance);

    expect(refusedWords(NoReasonToDecline::class, fn () => app(DeclineApproval::class)->handle($this->second, $request->id, " \u{A0} ")))
        ->toBe('Give a reason for declining. The person who asked reads it.');

    app(DeclineApproval::class)->handle($this->second, $request->id, 'The quote is from yesterday');
    $mine = app(PendingApprovals::class)->lastAskedBy($this->finance->id, PlatformRateChange::KIND, app(PlatformRates::class)->id());

    expect(currentRate())->toBe('1368.0000')
        ->and($mine?->outcomeWords())->toBe('Declined by Tolu K. at 11:16 am')
        ->and($mine?->closingNote)->toBe('The quote is from yesterday')
        ->and(app(AuditTrail::class)->latestFor('pending_approvals', $request->id)?->changes)->toMatchArray(['asked_by' => $this->finance->id, 'reason' => 'The quote is from yesterday'])
        // It can be asked for again.
        ->and(requestRate($this->finance)->isWaiting())->toBeTrue();
});

it('makes every end final: no later decision or withdrawal, saying who and when', function (string $end, string $words) {
    $request = requestRate($this->finance);
    app(Clock::class)->set('2026-12-26T10:40:00Z');
    match ($end) {
        'approved' => app(ApprovePlatformRateChange::class)->handle($this->second, $request->id),
        'declined' => app(DeclineApproval::class)->handle($this->second, $request->id, 'No'),
        'withdrawn' => app(WithdrawApproval::class)->handle($this->finance, $request->id),
        default => smallRateChange($this->admin, '1,370'),
    };
    app(Clock::class)->set('2026-12-26T10:50:00Z');

    foreach ([
        fn () => app(ApprovePlatformRateChange::class)->handle($this->admin, $request->id),
        fn () => app(DeclineApproval::class)->handle($this->admin, $request->id, 'No'),
        fn () => app(WithdrawApproval::class)->handle($this->finance, $request->id),
    ] as $act) {
        expect(refusedWords(TransitionRefused::class, $act))->toBe($words);
    }

    expect(fn () => DB::transaction(fn () => DB::table('pending_approvals')->where('id', $request->id)->update(['closing_note' => 'Changed'])))
        ->toThrow(QueryException::class, 'is final');
})->with([
    ['approved', 'Already approved by Tolu K. at 11:40 am. Nothing else was changed.'],
    ['declined', 'Already declined by Tolu K. at 11:40 am. Nothing else was changed.'],
    ['withdrawn', 'Already withdrawn by Ngozi A. at 11:40 am. Nothing else was changed.'],
    ['lapsed', 'Nothing was changed: this request lapsed at 11:40 am. Another rate went in force: ₦1,370.00 to the dollar.'],
]);

it('can be decided until the second before its expiry', function () {
    $request = requestRate($this->finance);
    app(Clock::class)->set('2026-12-26T22:59:59Z');
    app(ApprovePlatformRateChange::class)->handle($this->second, $request->id);

    expect(currentRate())->toBe('1414.5000');
});

it('has lapsed at its expiry and after, with no timer, for every decision', function (string $now, string $on) {
    $request = requestRate($this->finance);
    app(Clock::class)->set($now);
    $words = "Nothing was changed: this request lapsed at 12:00 am{$on}. Nobody decided it in time.";

    expect(requestNow($request)?->isLapsed())->toBeTrue()
        ->and(refusedWords(TransitionRefused::class, fn () => app(ApprovePlatformRateChange::class)->handle($this->second, $request->id)))->toBe($words)
        ->and(refusedWords(TransitionRefused::class, fn () => app(DeclineApproval::class)->handle($this->second, $request->id, 'No')))->toBe($words)
        ->and(refusedWords(TransitionRefused::class, fn () => app(WithdrawApproval::class)->handle($this->finance, $request->id)))->toBe($words)
        ->and(currentRate())->toBe('1368.0000')
        ->and(app(PendingApprovals::class)->countFor($this->admin))->toBe(0);
})->with([['2026-12-26T23:00:00Z', ''], ['2026-12-28T09:00:00Z', ' on Sun 27 Dec']]);

it('records an expired request as lapsed at its expiry when the next is asked or a rate is set', function (bool $byAsking) {
    $request = requestRate($this->finance);
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    $byAsking ? requestRate($this->second, '1,420') : smallRateChange($this->second, '1,370');
    $entry = app(AuditTrail::class)->latestFor('pending_approvals', $request->id);
    $row = DB::table('pending_approvals')->where('id', $request->id)->first();

    expect($row?->status)->toBe('lapsed')
        ->and($row?->closing_note)->toBe('Nobody decided it in time.')
        ->and(requestNow($request)?->closedAt?->toIso8601ZuluString())->toBe('2026-12-26T23:00:00Z')
        ->and([$entry?->action, $entry?->actorType])->toBe(['approvals.change_lapsed', 'system']);
})->with([true, false]);

it('lapses when a small change or an override goes in force, saying why, and a new one can be asked', function (bool $override) {
    $request = requestRate($this->finance);

    $override
        ? app(OverridePlatformRate::class)->handle($this->admin, '1,600', 'Central bank', '0', 'Re-based', currentRateVersion())
        : smallRateChange($this->finance, '1,370');

    expect(requestNow($request)?->isLapsed())->toBeTrue()
        ->and(requestNow($request)?->closingNote)->toBe('Another rate went in force: '.($override ? '₦1,600.00' : '₦1,370.00').' to the dollar.')
        ->and(requestRate($this->finance, $override ? '1,680' : '1,415')->isWaiting())->toBeTrue();
})->with([false, true]);

it('keeps waiting when a change is refused or the rate is only reconfirmed', function () {
    $request = requestRate($this->finance);
    app(ReconfirmPlatformRate::class)->handle($this->admin, currentRateVersion());
    refusedWords(RateChangeRefused::class, fn () => smallRateChange($this->admin, '1,430'));

    expect(requestNow($request)?->isWaiting())->toBeTrue();
});

it('counts the day again from the approved rate', function () {
    app(ApprovePlatformRateChange::class)->handle($this->second, requestRate($this->finance)->id);
    smallRateChange($this->finance, '1,440.00');
    expect(currentRate())->toBe('1440.0000');

    try {
        smallRateChange($this->finance, '1,460.00');
        $this->fail('The day\'s total passed 3%.');
    } catch (RateChangeRefused $e) {
        expect($e->why)->toBe(RateRefusal::NeedsSecondPerson)
            ->and($e->getMessage())->toContain("₦1,460.00 is 3.22% above ₦1,414.50, the rate a second person approved today. That is the day's total: every change since then counts.");
    }

    // From the next day it is only the rate the day began with.
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    smallRateChange($this->finance, '1,460.00');
    expect(currentRate())->toBe('1460.0000');
});

it('asks for the day\'s total, not only the last step', function () {
    smallRateChange($this->finance, '1,400.00');
    $request = requestRate($this->finance, '1,420.00');

    $words = app(PlatformRateChange::class)->describe($request->changeId);
    expect($words->why)->toContain('₦1,420.00 is 3.8% above ₦1,368.00, the rate the day began with.')
        ->and([$words->name, $words->rule])->toBe(['Platform Rate +1.43%', 'Above 3% on the day needs two']);
});

it('judges the next change from the later of the day\'s override and approval', function (bool $overrideFirst) {
    $approve = fn (string $rate) => app(ApprovePlatformRateChange::class)->handle($this->second, requestRate($this->finance, $rate)->id);
    $override = fn () => app(OverridePlatformRate::class)->handle($this->admin, '1,600', 'Central bank', '0', 'Re-based', currentRateVersion());

    if ($overrideFirst) {
        $override();
        $approve('1,680');
    } else {
        $approve('1,414.50');
        $override();
    }

    // Saved only because it is judged from the later one.
    smallRateChange($this->finance, $overrideFirst ? '1,700' : '1,620');

    expect(refusedWords(RateChangeRefused::class, fn () => smallRateChange($this->finance, $overrideFirst ? '1,735' : '1,656')))
        ->toContain($overrideFirst
            ? '₦1,735.00 is 3.27% above ₦1,680.00, the rate a second person approved today.'
            : "₦1,656.00 is 3.5% above ₦1,600.00, the rate set by today's override.");
})->with([true, false]);

it('refuses to approve once the rate is not the one it was asked against, and keeps it waiting', function () {
    $request = requestRate($this->finance);
    // No Action leaves this state: each new rate lapses the request.
    $id = '019a2b3c-4d5e-7f60-8a9b-0c1d2e3f4a5b';
    DB::table('platform_rate_versions')->insert([
        'id' => $id, 'version' => 2, 'previous_rate' => '1368', 'rate' => '1370', 'source' => 'Bank', 'spread' => '0', 'reason' => 'Up',
        'is_override' => false, 'set_by' => $this->admin->id, 'set_at' => '2026-12-26T10:16:00Z',
    ]);
    DB::table('platform_rates')->update(['version_in_force_id' => $id]);

    expect(refusedWords(ChangeNoLongerApplies::class, fn () => app(ApprovePlatformRateChange::class)->handle($this->second, $request->id)))
        ->toContain('the rate is no longer the one this was asked against')
        ->and(requestNow($request)?->isWaiting())->toBeTrue()
        ->and(DB::table('platform_rate_versions')->count())->toBe(2);
});

it('can be approved after whoever asked is deactivated, still naming both', function () {
    $request = requestRate($this->finance);
    StaffConsole::deactivate($this->finance);
    app(ApprovePlatformRateChange::class)->handle($this->second, $request->id);
    $line = app(PlatformRates::class)->history(1)[0];

    expect(currentRate())->toBe('1414.5000')
        ->and([$line->who, $line->secondPerson])->toBe(['Ngozi A.', 'Tolu K.']);
});

it('names the approver as confirming the rate, until somebody reconfirms it', function () {
    $rate = app(ApprovePlatformRateChange::class)->handle($this->second, requestRate($this->finance)->id);
    expect($rate->confirmedWords())->toBe('Set on Sat 26 Dec, 11:16 am by Ngozi A., approved by Tolu K.');

    app(Clock::class)->set('2026-12-27T09:00:00Z');
    expect(app(ReconfirmPlatformRate::class)->handle($this->admin, currentRateVersion())->confirmedWords())->toBe('Reconfirmed on Sun 27 Dec, 10:00 am by Ada F.');
});

it('lets only whoever asked withdraw, and then ask again', function () {
    $request = requestRate($this->finance);

    expect(refusedWords(TransitionRefused::class, fn () => app(WithdrawApproval::class)->handle($this->admin, $request->id)))
        ->toBe('Nothing was changed: only the person who asked for this can withdraw it.');

    app(WithdrawApproval::class)->handle($this->finance, $request->id);
    expect(requestNow($request)?->outcomeWords())->toBe('Withdrawn by Ngozi A. at 11:16 am')
        ->and(requestRate($this->finance)->isWaiting())->toBeTrue();
});

it('refuses Operations to ask or decide, naming who can, and somebody deactivated meanwhile', function () {
    $operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Obi');
    $request = requestRate($this->finance);

    expect(refusedWords(CapabilityRefused::class, fn () => requestRate($operations)))->toContain('is for Finance staff and Admins. Ask')
        ->and(refusedWords(CapabilityRefused::class, fn () => app(ApprovePlatformRateChange::class)->handle($operations, $request->id)))
        ->toBe('Nothing was changed: approving or declining a Platform Rate change is for Finance staff and Admins. Ask Ada Founder.')
        ->and(refusedWords(CapabilityRefused::class, fn () => app(DeclineApproval::class)->handle($operations, $request->id, 'No')))->toContain('is for Finance staff and Admins. Ask')
        ->and(refusedWords(CapabilityRefused::class, fn () => app(WithdrawApproval::class)->handle($operations, $request->id)))->toContain('is for Finance staff and Admins. Ask');

    $signedIn = $this->second;
    StaffConsole::deactivate($signedIn);
    expect(refusedWords(CapabilityRefused::class, fn () => app(ApprovePlatformRateChange::class)->handle($signedIn, $request->id)))->toContain('Your account is not active');
});

it('refuses an edit or a delete of what was asked in the database', function (string $statement, string $words) {
    requestRate($this->finance);

    expect(fn () => DB::transaction(fn () => DB::statement($statement)))->toThrow(QueryException::class, $words);
})->with([
    ["UPDATE pending_approvals SET reason = 'Another'", 'cannot be edited'],
    ["UPDATE pending_approvals SET expires_at = expires_at + interval '1 day'", 'cannot be edited'],
    ['DELETE FROM pending_approvals', 'DELETE is refused'],
    ['TRUNCATE pending_approvals', 'TRUNCATE is refused'],
    ['UPDATE platform_rate_requests SET rate = 1500', 'insert-only'],
    ['DELETE FROM platform_rate_requests', 'insert-only'],
]);

it('keeps one waiting request in the database, and a reason on each decline', function () {
    $request = requestRate($this->finance);
    $row = (array) DB::table('pending_approvals')->where('id', $request->id)->first();

    expect(fn () => DB::transaction(fn () => DB::table('pending_approvals')->insert([...$row, 'id' => '019a2b3c-4d5e-7f60-8a9b-0c1d2e3f4a5b', 'change_id' => '019a2b3c-4d5e-7f60-8a9b-0c1d2e3f4a5c'])))
        ->toThrow(QueryException::class, 'pending_approvals_one_waiting_unique')
        ->and(fn () => DB::transaction(fn () => DB::table('pending_approvals')->where('id', $request->id)->update(['status' => 'declined', 'closed_by' => $this->second->id, 'closed_at' => '2026-12-26T10:20:00Z'])))
        ->toThrow(QueryException::class, 'pending_approvals_closing_note_check')
        ->and(fn () => DB::transaction(fn () => DB::table('pending_approvals')->where('id', $request->id)->update(['status' => 'approved', 'closed_by' => $this->second->id, 'closed_at' => '2026-12-26T23:00:00Z'])))
        ->toThrow(QueryException::class, 'pending_approvals_closed_at_check');
});
