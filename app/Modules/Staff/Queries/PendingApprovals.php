<?php

namespace App\Modules\Staff\Queries;

use App\Modules\Shared\Approvals\TwoPersonChanges;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use App\Modules\Staff\Capabilities\CapabilityRegistry;
use App\Modules\Staff\Models\PendingApproval;
use App\Modules\Staff\Models\StaffMember;
use App\Modules\Staff\StatusTables\ApprovalStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Reads the changes that need a second person, of every kind (AD-23). A
 * person sees the kinds they can decide, and whatever they asked for
 * themselves. Read-only: a request past its expiry reads as lapsed here,
 * with no timer to move it.
 */
final class PendingApprovals
{
    public const NOT_DECIDED = 'Nobody decided it in time.';

    public function __construct(
        private readonly Clock $clock,
        private readonly TwoPersonChanges $changes,
        private readonly CapabilityRegistry $registry,
    ) {}

    public function find(string $id): ?Approval
    {
        return Str::isUuid($id) ? $this->read(PendingApproval::query()->whereKey($id))[0] ?? null : null;
    }

    /** The request, when $member may see it. */
    public function findFor(StaffMember $member, string $id): ?Approval
    {
        return Str::isUuid($id) ? $this->read($this->seenBy($member)->whereKey($id))[0] ?? null : null;
    }

    /** The change of $kind that waits about a record; null when none does or it has lapsed. */
    public function waitingAbout(string $kind, string $aboutId): ?Approval
    {
        return $this->read($this->waiting(PendingApproval::query())->where('kind', $kind)->where('about_id', $aboutId))[0] ?? null;
    }

    /**
     * Which of these records a change of $kind waits about.
     *
     * @param  list<string>  $aboutIds
     * @return list<string>
     */
    public function waitingAmong(string $kind, array $aboutIds): array
    {
        return array_values(array_map(strval(...), $this->waiting(PendingApproval::query())->where('kind', $kind)->whereIn('about_id', $aboutIds)->pluck('about_id')->all()));
    }

    /** The last change of $kind about a record that $requesterId asked for. */
    public function lastAskedBy(string $requesterId, string $kind, string $aboutId): ?Approval
    {
        return $this->read(PendingApproval::query()
            ->where('kind', $kind)->where('about_id', $aboutId)->where('requested_by', $requesterId)
            ->orderByDesc('requested_at')->orderByDesc('id')->limit(1))[0] ?? null;
    }

    /**
     * What waits that $member can decide or asked for, oldest first.
     *
     * @return list<Approval>
     */
    public function waitingFor(StaffMember $member): array
    {
        return $this->read($this->waiting($this->seenBy($member))->orderBy('requested_at')->orderBy('id'));
    }

    /**
     * The latest $limit that no longer wait, the last to end first.
     *
     * @return list<Approval>
     */
    public function closedFor(StaffMember $member, int $limit): array
    {
        return $this->read($this->seenBy($member)
            ->where(fn (Builder $query) => $query->where('status', '<>', ApprovalStatus::Waiting->value)->orWhere('expires_at', '<=', $this->clock->now()))
            ->orderByRaw('COALESCE(closed_at, expires_at) DESC')->orderByDesc('id')->limit($limit));
    }

    /** How many wait for $member to decide them; never their own. */
    public function countFor(StaffMember $member): int
    {
        return $this->waiting(PendingApproval::query())
            ->whereIn('kind', $this->decidedBy($member))
            ->where('requested_by', '<>', $member->id)
            ->count();
    }

    /**
     * @param  Builder<PendingApproval>  $query
     * @return Builder<PendingApproval>
     */
    private function waiting(Builder $query): Builder
    {
        return $query->where('status', ApprovalStatus::Waiting->value)->where('expires_at', '>', $this->clock->now());
    }

    /**
     * @return Builder<PendingApproval>
     */
    private function seenBy(StaffMember $member): Builder
    {
        return PendingApproval::query()
            ->whereIn('kind', $this->changes->kinds())
            ->where(fn (Builder $query) => $query->whereIn('kind', $this->decidedBy($member))->orWhere('requested_by', $member->id));
    }

    /**
     * The kinds $member can decide.
     *
     * @return list<string>
     */
    private function decidedBy(StaffMember $member): array
    {
        return array_values(array_filter(
            $this->changes->kinds(),
            fn (string $kind): bool => $this->registry->allows($member, $this->changes->of($kind)->capability()),
        ));
    }

    /**
     * @param  Builder<PendingApproval>  $query
     * @return list<Approval>
     */
    private function read(Builder $query): array
    {
        $rows = $query->get();
        $people = StaffMember::query()->whereKey($rows->pluck('requested_by')->merge($rows->pluck('closed_by'))->filter()->unique()->values()->all())->get()->keyBy('id');
        $now = $this->clock->now();
        $name = fn (?string $id): string => Format::person($people->get((string) $id)->name ?? 'Unknown', 'console');

        return array_values($rows->map(function (PendingApproval $row) use ($people, $now, $name): Approval {
            $expired = $row->status === ApprovalStatus::Waiting && $now->greaterThanOrEqualTo($row->expires_at);

            return new Approval(
                id: $row->id,
                kind: $row->kind,
                changeId: $row->change_id,
                requestedBy: $row->requested_by,
                requestedByName: $name($row->requested_by),
                requestedByRole: $people->get($row->requested_by)?->role->label() ?? '',
                requestedAt: $row->requested_at,
                reason: $row->reason,
                expiresAt: $row->expires_at,
                status: $expired ? ApprovalStatus::Lapsed : $row->status,
                closedByName: $row->closed_by === null ? null : $name($row->closed_by),
                closedAt: $expired ? $row->expires_at : $row->closed_at,
                closingNote: $expired ? self::NOT_DECIDED : $row->closing_note,
                asOf: $now,
            );
        })->all());
    }
}
