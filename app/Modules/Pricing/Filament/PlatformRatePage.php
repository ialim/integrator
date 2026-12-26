<?php

namespace App\Modules\Pricing\Filament;

use App\Modules\Pricing\Actions\RateChangeRefused;
use App\Modules\Pricing\Actions\ReconfirmPlatformRate;
use App\Modules\Pricing\Approvals\PlatformRateChange;
use App\Modules\Pricing\Capabilities\PricingCapabilities;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use App\Modules\Pricing\Queries\PlatformRateLine;
use App\Modules\Pricing\Queries\PlatformRates;
use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Filament\ConsolePageGuard;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Shared\Filament\GuardedByCapability;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * The Platform Rate page, in the rail's Money group (FR-20): the rate in
 * force with its source, spread and age, the rules that hold for a change,
 * and the history, newest first, which nobody can edit.
 *
 * A change that waits for a second person is shown above the rate, and
 * whoever asked for one that was declined or lapsed reads why.
 *
 * Finance and Admins set the rate in a dialog ({@see ManagesPlatformRate})
 * and reconfirm it once a day with one press. Operations sees the same page
 * with no buttons. The Actions refuse anyone else, whatever the screen shows.
 */
#[NeedsCapability(PricingCapabilities::VIEW_RATE)]
final class PlatformRatePage extends Page
{
    use GuardedByCapability;
    use ManagesPlatformRate;

    public const READ_ONLY = 'Set by Finance or an Admin. Only they can change or reconfirm it.';

    /** How many history lines show at first, and how many more each press adds. */
    public const LINES = 50;

    protected static ?string $slug = 'platform-rate';

    protected static ?string $title = 'Platform Rate';

    protected static ?string $navigationLabel = 'Platform Rate';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = ConsoleRail::MONEY;

    protected static ?int $navigationSort = 10;

    protected string $view = 'pricing::platform-rate';

    /** What the last change did, or why it was refused, in words. */
    #[Locked]
    public ?string $notice = null;

    #[Locked]
    public bool $noticeIsRefusal = false;

    /** The version on the person's screen: the one a press of "Reconfirm the rate" confirms. */
    #[Locked]
    public ?string $shownVersionId = null;

    #[Locked]
    public int $linesShown = self::LINES;

    public function getSubheading(): string
    {
        return 'What one US dollar costs us in naira. Reconfirm it each business day.';
    }

    /** The rate to draw; remembers which version the person is shown. */
    public function rateToShow(): ?PlatformRateInForce
    {
        $rate = app(PlatformRates::class)->inForce();
        $this->shownVersionId = $rate?->versionId;

        return $rate;
    }

    /**
     * @return list<PlatformRateLine>
     */
    public function historyLines(): array
    {
        return app(PlatformRates::class)->history($this->linesShown);
    }

    public function historyCount(): int
    {
        return app(PlatformRates::class)->historyCount();
    }

    public function showOlderLines(): void
    {
        $this->linesShown += self::LINES;
        $this->say('Showing '.min($this->linesShown, $this->historyCount()).' of '.$this->historyCount().' lines of the history.');
    }

    public function canSetRate(): bool
    {
        return app(ConsolePageGuard::class)->allows(PricingCapabilities::SET_RATE);
    }

    public function canOverrideRate(): bool
    {
        return app(ConsolePageGuard::class)->allows(PricingCapabilities::OVERRIDE_RATE);
    }

    /** The change that waits for a second person, if one does. */
    public function waitingRequest(): ?Approval
    {
        return app(PendingApprovals::class)->waitingAbout(PlatformRateChange::KIND, app(PlatformRates::class)->id());
    }

    /**
     * The person's own last request, when it was declined or lapsed and the
     * rate has not been changed or asked about by them since.
     */
    public function lastRefusedRequest(?PlatformRateInForce $rate): ?Approval
    {
        $last = app(PendingApprovals::class)->lastAskedBy((string) $this->actor()->getKey(), PlatformRateChange::KIND, app(PlatformRates::class)->id());
        $isRefused = $last !== null && ($last->isDeclined() || $last->isLapsed());

        return $isRefused && $rate !== null && $last->closedAt?->greaterThanOrEqualTo($rate->setAt) ? $last : null;
    }

    public function requestWords(Approval $request): ChangeWords
    {
        return app(PlatformRateChange::class)->describe($request->changeId);
    }

    public function isOwnRequest(Approval $request): bool
    {
        return $request->requestedBy === $this->actor()->getKey();
    }

    public function canDecideRequests(): bool
    {
        return app(ConsolePageGuard::class)->allows(PricingCapabilities::APPROVE_RATE);
    }

    public function approvalUrl(Approval $request): string
    {
        return route(ConsoleRail::APPROVALS_ROUTE, ['request' => $request->id]);
    }

    /** One press, no dialog. The Action refuses a second on the same day, saying who and when. */
    public function reconfirm(): void
    {
        try {
            $rate = app(ReconfirmPlatformRate::class)->handle($this->actor(), $this->shownVersionId);
            $this->say("Reconfirmed the rate for today: {$rate->words()}.");
        } catch (RateChangeRefused|AuthorizationException $e) {
            $this->say($e->getMessage(), refusal: true);
        }
    }

    /** Why "Reconfirm the rate" is off, in words; null when it can be pressed. */
    public function reconfirmOffBecause(?PlatformRateInForce $rate): ?string
    {
        return match (true) {
            $rate === null => 'Off because no rate is set yet.',
            $rate->isConfirmedToday => "Off because {$rate->confirmedTodayWords()} It can be reconfirmed again tomorrow.",
            default => null,
        };
    }

    private function actor(): Model
    {
        $member = Filament::auth()->user();
        abort_unless($member instanceof Model, 403, self::refusalWords());

        return $member;
    }

    private function say(string $notice, bool $refusal = false): void
    {
        $this->notice = $notice;
        $this->noticeIsRefusal = $refusal;
    }
}
