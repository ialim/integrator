<?php

namespace App\Modules\Staff\StatusTables;

use App\Modules\Shared\StatusTables\StatusTable;

/**
 * The states of a change that needs a second person (AD-23): it waits, and
 * then one of four ends, each final. A waiting row past its expiry reads as
 * lapsed at once; the row itself moves when something next touches it.
 */
enum ApprovalStatus: string implements StatusTable
{
    case Waiting = 'waiting';
    case Approved = 'approved';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
    case Lapsed = 'lapsed';

    public static function moves(): array
    {
        return [
            'approve' => ['from' => [self::Waiting], 'to' => self::Approved],
            'decline' => ['from' => [self::Waiting], 'to' => self::Declined],
            'withdraw' => ['from' => [self::Waiting], 'to' => self::Withdrawn],
            'lapse' => ['from' => [self::Waiting], 'to' => self::Lapsed],
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for a second person',
            self::Approved => 'Approved',
            self::Declined => 'Declined',
            self::Withdrawn => 'Withdrawn',
            self::Lapsed => 'Lapsed',
        };
    }
}
