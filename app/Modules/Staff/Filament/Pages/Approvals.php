<?php

namespace App\Modules\Staff\Filament\Pages;

use App\Modules\Shared\Approvals\ChangeWords;
use App\Modules\Shared\Approvals\GuardedChange;
use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Shared\Filament\GuardedByCapability;
use App\Modules\Staff\Capabilities\CapabilityRegistry;
use App\Modules\Staff\Capabilities\StaffCapabilities;
use App\Modules\Staff\Filament\DecidesApprovals;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\Queries\Approval;
use App\Modules\Staff\Queries\PendingApprovals;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The Approvals page, in the rail's Queues group (AD-23, UX-DR17): every
 * change that waits for a second person, oldest first, with one opened
 * beside the list, and the latest that ended. A person sees the kinds they
 * can decide and what they asked for themselves.
 *
 * The page knows no kind of change by name. Each module says in words what
 * its change does and makes it through its own Approve Action
 * ({@see TwoPersonChanges}); the dialogs are in {@see DecidesApprovals}.
 */
#[NeedsCapability(StaffCapabilities::USE_APPROVALS)]
final class Approvals extends Page
{
    use DecidesApprovals;
    use GuardedByCapability;

    /** How many ended requests show. */
    public const ENDED = 10;

    protected static ?string $slug = 'approvals';

    protected static ?string $title = 'Approvals';

    protected static ?string $navigationLabel = 'Approvals';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = ConsoleRail::QUEUES;

    protected static ?int $navigationSort = 10;

    protected string $view = 'staff::approvals';

    /** The request opened beside the list; empty opens the first that waits. */
    #[Url(as: 'request', except: '')]
    public string $opened = '';

    /** What the last decision did, or why it was refused, in words. */
    #[Locked]
    public ?string $notice = null;

    #[Locked]
    public bool $noticeIsRefusal = false;

    /** How many wait for the signed-in member; never their own. */
    public static function getNavigationBadge(): ?string
    {
        $member = Filament::auth()->user();
        $count = $member instanceof StaffMember ? app(PendingApprovals::class)->countFor($member) : 0;

        return $count === 0 ? null : (string) $count;
    }

    /** What the rail's count is read as: "2 waiting for a second person". */
    public static function getNavigationBadgeTooltip(): ?string
    {
        $count = self::getNavigationBadge();

        return $count === null ? null : "{$count} waiting for a second person";
    }

    public function getSubheading(): string
    {
        return 'Changes that need a second person. Oldest first.';
    }

    /**
     * @return list<Approval>
     */
    public function waiting(): array
    {
        return app(PendingApprovals::class)->waitingFor($this->member());
    }

    /**
     * @return list<Approval>
     */
    public function ended(): array
    {
        return app(PendingApprovals::class)->closedFor($this->member(), self::ENDED);
    }

    /**
     * The request to draw beside the list: the one asked for, or null when
     * it is not found; the first that waits only when none was asked for.
     *
     * @param  list<Approval>  $waiting
     */
    public function openedAmong(array $waiting): ?Approval
    {
        return $this->opened === ''
            ? $waiting[0] ?? null
            : app(PendingApprovals::class)->findFor($this->member(), $this->opened);
    }

    public function open(string $id): void
    {
        $this->opened = $id;
        $this->notice = null;
        $this->noticeIsRefusal = false;
        $this->dispatch('console-focus', id: 'approval-heading');
    }

    public function wordsOf(Approval $approval): ChangeWords
    {
        return app(TwoPersonChanges::class)->of($approval->kind)->describe($approval->changeId);
    }

    public function isOwn(Approval $approval): bool
    {
        return $approval->requestedBy === $this->member()->id;
    }

    /** Why Approve and Decline are off for whoever asked, naming who can. */
    public function offBecause(Approval $approval): string
    {
        $who = app(CapabilityRegistry::class)->whoCan(app(TwoPersonChanges::class)->of($approval->kind)->capability());

        return "Off because you asked for this change, so somebody else must decide it. It can be decided by {$who}.";
    }

    /** Why this person, who can decide the request, cannot approve it yet; null when they can. */
    public function notYetBecause(Approval $approval): ?string
    {
        $change = app(TwoPersonChanges::class)->of($approval->kind);

        return $change instanceof GuardedChange ? $change->notYet($this->member(), $approval->changeId) : null;
    }

    private function member(): StaffMember
    {
        $member = Filament::auth()->user();
        abort_unless($member instanceof StaffMember, 403, self::refusalWords());

        return $member;
    }

    private function say(string $notice, bool $refusal = false): void
    {
        $this->notice = $notice;
        $this->noticeIsRefusal = $refusal;
    }
}
