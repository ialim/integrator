<?php

use App\Modules\Pricing\Actions\ApprovePlatformRateChange;
use App\Modules\Pricing\Actions\RequestPlatformRateChange;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Actions\Action;
use App\Modules\Shared\Approvals\ChangeNoLongerApplies;
use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Approvals\TwoPersonChange;
use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\Capabilities\CapabilityDeclarations;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Actions\DeclineApproval;
use App\Modules\Staff\Actions\OpenApproval;
use App\Modules\Staff\Actions\RecordApproval;
use App\Modules\Staff\Capabilities\CapabilityRefused;
use App\Modules\Staff\Filament\Pages\Approvals;
use App\Modules\Staff\Locks\LockPendingApproval;
use App\Modules\Staff\Locks\LockStaffMember;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Models\StaffRole;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use Filament\Navigation\NavigationManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\OnSale;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

/** A second kind of change, known to nothing but this test: Admins alone decide it. */
final class FakeLampChange extends Action implements TwoPersonChange
{
    public const KIND = 'test.lamp';

    public const CAPABILITY = 'test.lamp.approve';

    public static bool $isLit = false;

    public static bool $isBroken = false;

    public function ask(StaffMember $actor): Approval
    {
        return $this->transaction(function () use ($actor): Approval {
            app(LockStaffMember::class)->handle($actor->id);

            return app(OpenApproval::class)->handle($actor, self::KIND, Id::generate(), Id::generate(), 'It is dark', app(Clock::class)->now()->addDays(3));
        });
    }

    public function capability(): string
    {
        return self::CAPABILITY;
    }

    public function describe(string $changeId): ChangeWords
    {
        return new ChangeWords('Lamp on', 'Lamp: off to on', 'Lamps need two', 'A lamp is bright.', ['The lamp is lit.'], ['Bulb' => 'LED <b>9 W</b>']);
    }

    public function approve(Model $actor, string $approvalId, string $note): string
    {
        return $this->transaction(function () use ($actor, $approvalId, $note): string {
            app(LockStaffMember::class)->handle((string) $actor->getKey());
            app(LockPendingApproval::class)->handle($approvalId);
            app(RecordApproval::class)->handle($actor, self::KIND, $approvalId, $note);

            if (self::$isBroken) {
                throw new ChangeNoLongerApplies('Nothing was changed: the lamp is broken.');
            }

            self::$isLit = true;

            return 'Approved. The lamp is lit.';
        });
    }
}

beforeEach(function () {
    $this->withoutVite();
    StaffConsole::useConsole();
    FakeLampChange::$isLit = FakeLampChange::$isBroken = false;
    app(CapabilityDeclarations::class)->declare(FakeLampChange::CAPABILITY, 'Deciding about lamps');
    app(TwoPersonChanges::class)->declare(FakeLampChange::KIND, FakeLampChange::class);
    app(Clock::class)->set('2026-12-25T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    $this->second = StaffConsole::active($this->admin, StaffRole::Finance, 'Tolu Kay');
    app(SetPlatformRate::class)->handle($this->admin, '1,368.00', 'Our bank', '6.00', 'The first rate', true);
    app(Clock::class)->set('2026-12-26T10:16:00Z');
    $this->ask = fn (?StaffMember $as = null): Approval => app(RequestPlatformRateChange::class)->handle($as ?? $this->finance, '1,414.50', 'Our bank, 10:45 am', '6', 'The bank moved', (string) app(PlatformRates::class)->inForce()?->versionId);
});

afterEach(fn () => app(Clock::class)->reset());

/** What the rail's Approvals link reads as, spaces folded. */
function approvalsLink(string $html): string
{
    preg_match('#<a[^>]*href="[^"]*/console/approvals"[^>]*>(.*?)</a>#s', $html, $match);

    return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<span aria-hidden="true">.*?</span>#s', '', $match[1] ?? ''))));
}

it('says everything about a waiting rate change, and that no Product is on sale to compare', function () {
    ($this->ask)();
    app(Clock::class)->set('2026-12-26T10:40:00Z');
    StaffConsole::signIn($this, $this->second);

    $html = $this->get('/console/approvals')->assertOk()
        ->assertSeeInOrder(['Waiting for a second person', 'Platform Rate +3.4%', 'Asked by Ngozi A., Finance', 'Waiting 24 min. Above 3% needs two.', 'No longer waiting', 'No request has ended yet.'])
        ->assertSeeInOrder([
            'Platform Rate: ₦1,368.00 to ₦1,414.50', 'Ngozi A., Finance, at 11:16 am', 'The bank moved', 'Our bank, 10:45 am', '₦6.00', 'At 12:00 am on Sun 27 Dec',
            'What approving it does', 'The rate goes from ₦1,368.00 to ₦1,414.50 to the dollar', 'What Products would cost', 'No Product is on sale with a price, so there is nothing to compare.', 'Why two people', '₦1,414.50 is 3.4% above ₦1,368.00, the rate in force.',
            'Approve the change…', 'Decline…',
        ])
        ->assertDontSee('Carts')
        ->assertDontSee('Withdraw the request…')
        ->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and(approvalsLink($html))->toBe('Approvals 1 waiting for a second person');
});

it('shows what a waiting rate change does to real Products, and no longer once it is decided', function () {
    OnSale::product($this->admin, 'NVR-0001', '100');
    OnSale::product($this->admin, 'NVR-0002', '10');
    $request = ($this->ask)();
    $this->actingAs($this->second, 'staff');

    Livewire::test(Approvals::class)
        ->assertSeeInOrder([
            'What Products would cost', 'The two Products on sale with a price.', 'Selling Price of one unit in naira, VAT included, with no discount', 'Product', 'Now', 'After',
            'NVR-0002 · Recorder NVR-0002', '₦18,382.50', '₦19,007.34', 'NVR-0001 · Recorder NVR-0001', '₦183,825.00', '₦190,073.44',
        ])
        ->callAction('decline', data: ['reason' => 'No'], arguments: ['approval' => $request->id])
        ->assertDontSee('What Products would cost');
});

it('counts in the rail only what the person can decide, never their own, and nothing when none waits', function () {
    $link = function (StaffMember $as): string {
        // Filament builds the rail once a request; the test's application lives through several.
        app()->forgetInstance(NavigationManager::class);
        $this->flushSession();
        StaffConsole::signIn($this, $as);

        return approvalsLink((string) $this->get('/console/today')->assertOk()->getContent());
    };
    expect($link($this->admin))->toBe('Approvals');

    ($this->ask)();
    app(FakeLampChange::class)->ask($this->second);

    expect($link($this->admin))->toBe('Approvals 2 waiting for a second person')
        ->and($link($this->second))->toBe('Approvals 1 waiting for a second person')
        ->and($link($this->finance))->toBe('Approvals')
        ->and($link(StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Obi')))->toBe('');
});

it('approves from the dialog, keeps the request open as approved, and refreshes the rail', function () {
    $request = ($this->ask)();
    $this->actingAs($this->second, 'staff');

    Livewire::test(Approvals::class)
        ->mountAction('approve', ['approval' => $request->id])
        ->assertMountedActionModalSee('Platform Rate: ₦1,368.00 to ₦1,414.50.')
        ->assertMountedActionModalSee('Your note (optional)')
        ->setActionData(['note' => 'Matches the quote'])
        ->callMountedAction()
        ->assertSet('notice', 'Approved. The Platform Rate is now ₦1,414.50 to the dollar.')
        ->assertSet('noticeIsRefusal', false)
        ->assertDispatched('refresh-sidebar')
        ->assertDispatched('console-focus', id: 'approval-heading')
        ->assertSee('Nothing is waiting.')
        ->assertSee('Approved by Tolu K. at 11:16 am')
        ->assertSee('Matches the quote')
        ->assertDontSee('Approve the change…');

    expect(app(PlatformRates::class)->inForce()?->rate)->toBe('1414.5000');
});

it('shows whoever asked the buttons off, with the reason, and lets them withdraw', function () {
    $request = ($this->ask)();
    $this->actingAs($this->finance, 'staff');

    $page = Livewire::test(Approvals::class)
        ->assertSee('Asked by you')
        ->assertSee('Off because you asked for this change, so somebody else must decide it. It can be decided by Finance staff and Admins.');

    expect(substr_count($page->html(), 'aria-disabled="true" aria-describedby="approval-off-why"'))->toBe(2);

    // The server refuses what the page does not offer.
    $page->callAction('approve', arguments: ['approval' => $request->id])
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('Nothing was changed: you asked for this, so somebody else must decide it.')
        ->callAction('withdraw', arguments: ['approval' => $request->id])
        ->assertSet('notice', 'Withdrawn. Nothing was changed.')
        ->assertSee('Withdrawn by Ngozi A. at 11:16 am');

    expect(app(PlatformRates::class)->inForce()?->rate)->toBe('1368.0000');
});

it('refuses a decline without a reason beside the field, then shows the reason to whoever asked', function () {
    $request = ($this->ask)();
    $this->actingAs($this->second, 'staff');

    Livewire::test(Approvals::class)
        ->callAction('decline', data: ['reason' => ' '], arguments: ['approval' => $request->id])
        ->assertHasActionErrors(['reason'])
        ->assertActionMounted('decline')
        ->assertMountedActionModalSeeHtml('href="#approval-reason"')
        ->setActionData(['reason' => 'The quote is <i>old</i>'])
        ->callMountedAction()
        ->assertSet('notice', 'Declined. Ngozi A. is shown your reason.');

    $this->actingAs($this->finance, 'staff');
    Livewire::test(Approvals::class, ['opened' => $request->id])
        ->assertSeeInOrder(['Declined by Tolu K. at 11:16 am', 'Why it was declined', 'The quote is <i>old</i>'])
        // What approving it would do is no longer listed.
        ->assertDontSee('It is in force at once.')
        ->assertDontSee('What approving it does');
});

it('tells the second of two people who decided and when, from a page opened before', function () {
    $request = ($this->ask)();
    $this->actingAs($this->admin, 'staff');
    $page = Livewire::test(Approvals::class)->mountAction('approve', ['approval' => $request->id]);
    app(Clock::class)->set('2026-12-26T10:40:00Z');
    app(ApprovePlatformRateChange::class)->handle($this->second, $request->id);

    $page->callMountedAction()
        ->assertSet('mountedActions', [])
        ->assertSet('noticeIsRefusal', true)
        ->assertSet('notice', 'Already approved by Tolu K. at 11:40 am. Nothing else was changed.');
});

it('shows a request past its expiry as lapsed, and refuses to decide it', function () {
    $request = ($this->ask)();
    $this->actingAs($this->admin, 'staff');
    $page = Livewire::test(Approvals::class)->mountAction('approve', ['approval' => $request->id]);
    app(Clock::class)->set('2026-12-27T09:00:00Z');

    $page->callMountedAction()
        ->assertSee('Nothing was changed: this request lapsed at 12:00 am. Nobody decided it in time.')
        ->assertSee('Nothing is waiting.')
        ->assertSee('Lapsed at 12:00 am');
});

it('draws and decides a second kind it knows nothing of, oldest first, for whoever can decide it', function () {
    $lamp = app(FakeLampChange::class)->ask($this->finance);
    app(Clock::class)->advance('1 minute');
    $rate = ($this->ask)();
    $this->actingAs($this->admin, 'staff');

    Livewire::test(Approvals::class)
        ->assertSeeInOrder(['Lamp on', 'Lamps need two', 'Platform Rate +3.4%', 'Lamp: off to on', 'LED <b>9 W</b>', 'A lamp is bright.'])
        ->call('open', $rate->id)
        ->assertSee('Platform Rate: ₦1,368.00 to ₦1,414.50')
        ->assertDontSee('Lamp: off to on')
        ->callAction('approve', arguments: ['approval' => $lamp->id])
        ->assertSet('notice', 'Approved. The lamp is lit.');

    expect(FakeLampChange::$isLit)->toBeTrue()
        ->and(app(PendingApprovals::class)->find($rate->id)?->isWaiting())->toBeTrue();
});

it('keeps a request waiting when the change\'s own guard refuses it', function () {
    $lamp = app(FakeLampChange::class)->ask($this->finance);
    FakeLampChange::$isBroken = true;
    $this->actingAs($this->admin, 'staff');

    Livewire::test(Approvals::class)
        ->callAction('approve', arguments: ['approval' => $lamp->id])
        ->assertSet('noticeIsRefusal', true)
        ->assertSet('notice', 'Nothing was changed: the lamp is broken.');
    expect(app(PendingApprovals::class)->find($lamp->id)?->isWaiting())->toBeTrue();
});

it('hides a kind the person can neither decide nor asked for, by address and by call', function () {
    $lamp = app(FakeLampChange::class)->ask($this->finance);
    // Another request this person can decide waits, and never opens in its place.
    ($this->ask)();
    $this->actingAs($this->second, 'staff');

    foreach ([$lamp->id, 'not-an-id'] as $id) {
        Livewire::withQueryParams(['request' => $id])->test(Approvals::class)
            ->assertSeeHtml('<h2 id="approval-heading" class="console-panel-heading" tabindex="-1">That request was not found</h2>')
            ->assertSee('Platform Rate +3.4%')
            ->assertDontSee('Approve the change…')
            ->assertDontSee('Lamp')
            ->callAction('decline', data: ['reason' => 'No'], arguments: ['approval' => $id])
            ->assertSet('notice', 'Nothing was changed: that request was not found.')
            ->assertSet('opened', $id)
            ->assertSee('That request was not found')
            ->assertDontSee('Approve the change…')
            ->assertDispatched('console-focus', id: 'approval-heading');
    }

    // With no id, the first that waits opens.
    Livewire::withQueryParams([])->test(Approvals::class)->assertDontSee('That request was not found')->assertSee('Approve the change…');

    // Whoever asked sees it, though they cannot decide it.
    $this->actingAs($this->finance, 'staff');
    Livewire::test(Approvals::class)->assertSee('Lamp: off to on')->assertSee('It can be decided by Admins.');
    expect(DB::table('pending_approvals')->where('status', 'waiting')->count())->toBe(2);
});

it('refuses a member who may use the page but not decide this kind, in the Actions themselves', function () {
    $lamp = app(FakeLampChange::class)->ask($this->finance);

    expect(fn () => app(DeclineApproval::class)->handle($this->second, $lamp->id, 'No'))->toThrow(CapabilityRefused::class)
        ->and(fn () => app(FakeLampChange::class)->approve($this->second, $lamp->id, ''))->toThrow(CapabilityRefused::class)
        ->and(FakeLampChange::$isLit)->toBeFalse()
        ->and(DB::table('pending_approvals')->where('id', $lamp->id)->value('status'))->toBe('waiting');
});

it('lists what no longer waits, the last to end first, with one that expired and was never moved', function () {
    $rate = ($this->ask)();
    $approved = app(FakeLampChange::class)->ask($this->finance);
    app(FakeLampChange::class)->approve($this->admin, $approved->id, '');
    app(Clock::class)->set('2026-12-27T09:00:00Z');
    $declined = app(FakeLampChange::class)->ask($this->finance);
    app(DeclineApproval::class)->handle($this->admin, $declined->id, 'No');
    app(FakeLampChange::class)->ask($this->finance);
    $ended = fn (int $limit): array => array_map(fn (Approval $approval): string => $approval->id, app(PendingApprovals::class)->closedFor($this->admin, $limit));

    expect(DB::table('pending_approvals')->where('id', $rate->id)->value('status'))->toBe('waiting')
        ->and($ended(10))->toBe([$declined->id, $rate->id, $approved->id])
        ->and($ended(2))->toBe([$declined->id, $rate->id]);
});

it('refuses Operations the page in words naming who can', function () {
    StaffConsole::signIn($this, StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Obi'));

    $this->get('/console/approvals')->assertForbidden()->assertSee('The Approvals page is for Finance staff and Admins. Ask Ada Founder.');
});
