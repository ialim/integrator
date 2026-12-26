<?php

use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Filament\PlatformRatePage;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Staff\Models\StaffRole;
use Database\Factories\Pricing\PlatformRateFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Support\StaffConsole;

uses(RefreshDatabase::class);

const RATE_FORM = ['rate' => '1,360.00', 'source' => 'Our bank, 9:30 am', 'spread' => '6.00', 'reason' => 'The bank moved'];

beforeEach(function () {
    $this->withoutVite();
    StaffConsole::useConsole();
    app(Clock::class)->set('2026-12-25T09:00:00Z');
    $this->admin = StaffConsole::admin();
    $this->finance = StaffConsole::active($this->admin, StaffRole::Finance, 'Ngozi Ade');
    $this->yesterday = fn () => PlatformRateFactory::new()->create(['actor' => $this->finance]);
    $this->today = fn () => app(Clock::class)->set('2026-12-26T09:00:00Z');
});

afterEach(fn () => app(Clock::class)->reset());

it('shows the rate, its source, spread and age, the rules and the history, with no Edit or Delete', function () {
    ($this->yesterday)();
    ($this->today)();
    StaffConsole::signIn($this, $this->finance);

    $html = $this->get('/console/platform-rate')->assertOk()
        ->assertSee('data-group-label="Money"', false)
        ->assertSeeInOrder(['In force now', '₦1,350.00 to the dollar', "Our bank's dollar rate at 8:40 am", '₦6.00', 'Set on Fri 25 Dec, 10:00 am by Ngozi A.', '24 h old'])
        ->assertSeeInOrder(['The rules', 'more than ₦5', 'above 3%', 'above 10%'])
        ->assertSeeInOrder(['newest first', 'First rate', 'None before it'])
        ->assertSee('Change the rate…')
        ->assertDontSee('48 hours')
        ->assertDontSee('Pause new orders')
        ->getContent();

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->not->toMatch('/>\s*(Edit|Delete)\b/')
        ->and($html)->not->toContain('aria-disabled="true" aria-describedby="platform-rate-off-why"');
});

it('lists the history newest first, and shows older lines on asking', function () {
    ($this->yesterday)();

    for ($day = 0; $day < PlatformRatePage::LINES + 3; $day++) {
        app(Clock::class)->advance('1 day');
        app(ReconfirmPlatformRate::class)->handle($this->admin, app(PlatformRates::class)->inForce()?->versionId);
    }

    $this->actingAs($this->finance, 'staff');
    Livewire::test(PlatformRatePage::class)
        ->assertSee('Showing 50 of 54.')
        ->assertDontSee('First rate')
        ->call('showOlderLines')
        ->assertSee('First rate')
        ->assertSet('notice', 'Showing 54 of 54 lines of the history.')
        ->assertDontSee('Show older lines');
});

it('sets a rate from the dialog and says so', function () {
    ($this->yesterday)();
    ($this->today)();
    $this->actingAs($this->finance, 'staff');

    Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: RATE_FORM)
        ->assertHasNoActionErrors()
        ->assertSet('notice', 'The Platform Rate is now ₦1,360.00 to the dollar.')
        ->assertSee('+₦10.00, +0.74%')
        ->assertSee("Off because the rate was set today at 10:00 am by Ngozi A., which counts as today's reconfirmation. It can be reconfirmed again tomorrow.")
        ->assertSeeHtml('aria-describedby="platform-rate-off-why"');
});

it('shows every refused value beside its field and at the top of the dialog, all at once', function () {
    ($this->yesterday)();
    $this->actingAs($this->finance, 'staff');

    Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: ['rate' => '', 'source' => '', 'spread' => '-1', 'reason' => ''])
        ->assertHasActionErrors(['rate', 'source', 'spread', 'reason'])
        ->assertActionMounted('change')
        ->assertMountedActionModalSee('There are 4 problems. Nothing was saved.')
        ->assertMountedActionModalSeeHtml('href="#platform-rate-spread"')
        ->assertMountedActionModalSeeHtml('id="platform-rate-spread"');
});

it('refuses a change that needs a second person beside the rate, for Finance and Admin, with no override', function (bool $asAdmin) {
    ($this->yesterday)();
    ($this->today)();
    $this->actingAs($asAdmin ? $this->admin : $this->finance, 'staff');

    Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: [...RATE_FORM, 'rate' => '1,485.00'])
        ->assertHasActionErrors(['rate'])
        ->assertActionMounted('change')
        ->assertMountedActionModalSee('Above 3% a second person is needed.');

    expect(app(PlatformRates::class)->inForce()?->rate)->toBe('1350.0000');
})->with([false, true]);

it('refuses Finance a probable typing error beside the rate, naming Admin', function () {
    ($this->yesterday)();
    $this->actingAs($this->finance, 'staff');

    Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: [...RATE_FORM, 'rate' => '13,680.00'])
        ->assertHasActionErrors(['rate'])
        ->assertActionMounted('change')
        ->assertMountedActionModalSee('an Admin can override this with a reason');
});

it('asks an Admin to confirm an override with a reason, then sets it', function () {
    ($this->yesterday)();
    ($this->today)();
    $this->actingAs($this->admin, 'staff');

    $page = Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: [...RATE_FORM, 'rate' => '13,680.00'])
        ->assertActionMounted(['change', 'overrideRate'])
        ->assertMountedActionModalSee('Override the check and set ₦13,680.00 to the dollar?')
        ->assertMountedActionModalSee('is 913.33% above ₦1,350.00, the rate in force.');

    expect(app(PlatformRates::class)->inForce()?->rate)->toBe('1350.0000');

    $page->setActionData(['reason' => ' '])
        ->callMountedAction()
        ->assertHasActionErrors(['reason'])
        ->assertActionMounted(['change', 'overrideRate'])
        ->assertMountedActionModalSeeHtml('href="#platform-rate-override-reason"');

    // Draw every mounted dialog, as a full redraw does: only the one on top lists the refusal.
    $dialogs = $page->call('forceRender')->html();
    expect($dialogs)->toContain('id="platform-rate-spread"')
        ->and(substr_count($dialogs, 'data-error-summary'))->toBe(1);

    $page->setActionData(['reason' => 'The naira was re-based'])
        ->callMountedAction()
        ->assertSet('mountedActions', [])
        ->assertSet('notice', 'The Platform Rate is now ₦13,680.00 to the dollar, set by override.')
        ->assertSee('Changed by override')
        ->assertSee('The naira was re-based');
});

it('closes both dialogs and overrides nothing when the rate changed while the override was open', function () {
    ($this->yesterday)();
    ($this->today)();
    $this->actingAs($this->admin, 'staff');
    $page = Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: [...RATE_FORM, 'rate' => '13,680.00'])
        ->assertActionMounted(['change', 'overrideRate']);
    app(SetPlatformRate::class)->handle($this->finance, ...RATE_FORM);

    $page->callMountedAction()
        ->assertSet('mountedActions', [])
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('Nothing was changed: the rate changed while you were confirming the override. It is now ₦1,360.00 to the dollar.');
    expect(app(PlatformRates::class)->inForce()?->rate)->toBe('1360.0000');
});

it('shows the first rate back in words and saves it only once confirmed; going back keeps what was typed', function () {
    $this->actingAs($this->finance, 'staff');

    $page = Livewire::test(PlatformRatePage::class)
        ->assertSee('No rate is set yet.')
        ->assertSee('Off because no rate is set yet.')
        ->assertSee('Set the first rate…')
        ->callAction('change', data: [...RATE_FORM, 'rate' => '1368'])
        ->assertActionMounted(['change', 'confirmFirstRate'])
        ->assertMountedActionModalSee('Is ₦1,368.00 to the dollar right?');

    expect(app(PlatformRates::class)->inForce())->toBeNull();

    $page->call('unmountAction', false)
        ->assertActionMounted('change')
        ->assertActionDataSet(['rate' => '1368', 'source' => 'Our bank, 9:30 am'])
        ->callMountedAction()
        ->callMountedAction()
        ->assertSet('mountedActions', [])
        ->assertSet('notice', 'The Platform Rate is now ₦1,368.00 to the dollar.');
});

it('closes both dialogs and says why when somebody else set the first rate meanwhile', function () {
    $this->actingAs($this->finance, 'staff');
    $page = Livewire::test(PlatformRatePage::class)->callAction('change', data: [...RATE_FORM, 'rate' => '13,680']);
    PlatformRateFactory::new()->create(['actor' => $this->admin, 'rate' => '1,368']);

    $page->callMountedAction()
        ->assertSet('mountedActions', [])
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('refused as a probable typing error');
    expect(app(PlatformRates::class)->inForce()?->rate)->toBe('1368.0000');
});

it('closes both dialogs and says so when somebody else set the same first rate meanwhile', function () {
    $this->actingAs($this->finance, 'staff');
    $page = Livewire::test(PlatformRatePage::class)
        ->callAction('change', data: [...RATE_FORM, 'rate' => '1,368'])
        ->assertActionMounted(['change', 'confirmFirstRate']);
    PlatformRateFactory::new()->create(['actor' => $this->admin, 'rate' => '1,368']);

    $page->callMountedAction()
        ->assertSet('mountedActions', [])
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('Nothing was changed: The rate is already ₦1,368.00 to the dollar.');
    expect(DB::table('platform_rate_versions')->count())->toBe(1);
});

it('reconfirms only the rate the open page shows', function () {
    ($this->yesterday)();
    $this->actingAs($this->finance, 'staff');
    $page = Livewire::test(PlatformRatePage::class)->assertSee('₦1,350.00 to the dollar');
    app(SetPlatformRate::class)->handle($this->admin, ...RATE_FORM);
    ($this->today)();

    $page->call('reconfirm')
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('Nothing was recorded: the rate changed after you opened this page. It is now ₦1,360.00 to the dollar.');
    expect(DB::table('platform_rate_reconfirmations')->count())->toBe(0);
});

it('reconfirms with one press, and refuses the second press saying who and when', function () {
    ($this->yesterday)();
    ($this->today)();
    $this->actingAs($this->admin, 'staff');
    $second = Livewire::test(PlatformRatePage::class);

    $this->actingAs($this->finance, 'staff');
    Livewire::test(PlatformRatePage::class)
        ->call('reconfirm')
        ->assertSet('notice', 'Reconfirmed the rate for today: ₦1,350.00 to the dollar.')
        ->assertSee('Off because the rate was reconfirmed today at 10:00 am by Ngozi A. It can be reconfirmed again tomorrow.')
        ->assertSee('No change');

    $this->actingAs($this->admin, 'staff');
    $second->call('reconfirm')->assertSet('noticeIsRefusal', true)
        ->assertSee('Nothing more was recorded: the rate was reconfirmed today at 10:00 am by Ngozi A.');

    expect(DB::table('platform_rate_reconfirmations')->count())->toBe(1);
});

it('opens for Operations read-only, and refuses what the page does not offer', function () {
    ($this->yesterday)();
    ($this->today)();
    $operations = StaffConsole::active($this->admin, StaffRole::Operations, 'Chika Obi');
    StaffConsole::signIn($this, $operations);

    $this->get('/console/platform-rate')->assertOk()
        ->assertSee('₦1,350.00 to the dollar')
        ->assertSee(PlatformRatePage::READ_ONLY)
        ->assertDontSee('Reconfirm the rate</button>', false)
        ->assertDontSee('Change the rate…');

    Livewire::test(PlatformRatePage::class)
        ->assertActionHidden('change')
        ->call('reconfirm')
        ->assertSet('noticeIsRefusal', true)
        ->assertSee('setting and reconfirming the Platform Rate is for Finance staff and Admins.');

    expect(DB::table('platform_rate_reconfirmations')->count())->toBe(0);
});

it('has no route for the rate outside the console', function () {
    $outside = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => ! str_starts_with($route->uri(), 'console'))
        ->filter(fn ($route) => str_contains($route->uri(), 'rate') || str_starts_with(ltrim($route->getActionName(), '\\'), 'App\\Modules\\Pricing\\'));

    expect($outside->map(fn ($route) => $route->uri())->values()->all())->toBe([]);
});
