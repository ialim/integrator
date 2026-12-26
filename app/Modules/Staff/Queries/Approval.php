<?php

namespace App\Modules\Staff\Queries;

use App\Modules\Shared\Formats\Format;
use App\Modules\Staff\StatusTables\ApprovalStatus;
use Carbon\CarbonImmutable;

/**
 * A change that needs a second person, as read at `asOf`: past its expiry it
 * is lapsed, whatever its row still says. People are named as the console
 * names them, "Ngozi A.".
 */
final class Approval
{
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $changeId,
        public readonly string $requestedBy,
        public readonly string $requestedByName,
        /** "Finance" */
        public readonly string $requestedByRole,
        public readonly CarbonImmutable $requestedAt,
        public readonly string $reason,
        public readonly CarbonImmutable $expiresAt,
        public readonly ApprovalStatus $status,
        public readonly ?string $closedByName,
        public readonly ?CarbonImmutable $closedAt,
        /** The approver's note, the reason it was declined, or why it lapsed. */
        public readonly ?string $closingNote,
        public readonly CarbonImmutable $asOf,
    ) {}

    public function isWaiting(): bool
    {
        return $this->status === ApprovalStatus::Waiting;
    }

    public function isDeclined(): bool
    {
        return $this->status === ApprovalStatus::Declined;
    }

    public function isLapsed(): bool
    {
        return $this->status === ApprovalStatus::Lapsed;
    }

    /** "at 11:16 am", or on another day "at 11:16 am on Fri 25 Dec". */
    public function askedWhen(): string
    {
        return $this->at($this->requestedAt);
    }

    /** "at 12:00 am on Sun 27 Dec". */
    public function lapsesWhen(): string
    {
        return $this->at($this->expiresAt);
    }

    /** "24 min", "Under 1 min", "2 days": how long it has waited. */
    public function ageWords(): string
    {
        $seconds = max(1, $this->asOf->getTimestamp() - $this->requestedAt->getTimestamp());
        $days = intdiv($seconds, 86_400);

        return $days >= 2 ? "{$days} days" : ucfirst(Format::timeLeft($seconds));
    }

    /** "Approved by Tolu K. at 11:40 am", "Lapsed at 12:00 am on Sun 27 Dec", "Waiting for a second person". */
    public function outcomeWords(): string
    {
        if ($this->closedAt === null) {
            return $this->status->label();
        }

        return $this->status->label().($this->closedByName === null ? '' : " by {$this->closedByName}").' '.$this->at($this->closedAt);
    }

    /** Why it can no longer be decided or withdrawn: "Already approved by Tolu K. at 11:40 am. Nothing else was changed." */
    public function closedWords(): string
    {
        if ($this->isLapsed()) {
            return 'Nothing was changed: this request lapsed '.($this->closedAt === null ? '' : $this->at($this->closedAt)).". {$this->closingNote}";
        }

        return 'Already '.lcfirst($this->outcomeWords()).'. Nothing else was changed.';
    }

    private function at(CarbonImmutable $instant): string
    {
        $day = Format::date($instant, $this->asOf);

        return 'at '.Format::time($instant).($day === Format::date($this->asOf, $this->asOf) ? '' : " on {$day}");
    }
}
