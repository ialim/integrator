<?php

namespace App\Modules\Catalogue\StatusTables;

use App\Modules\Shared\StatusTables\StatusTable;

/**
 * One version of a Supplier's paper, and the moves between its states
 * (AD-4): Incoming while its file is sent and checked; Current once its
 * checks pass; then Replaced by a later version, or Withdrawn. Both are
 * final: nothing brings an older version back. Expired is not a state: it is
 * a Current version read after its expiry day.
 */
enum SupplierPaperStatus: string implements StatusTable
{
    case Incoming = 'incoming';
    case Current = 'current';
    case Replaced = 'replaced';
    case Withdrawn = 'withdrawn';

    public const PROMOTE = 'promote';

    public const REPLACE = 'replace';

    public const WITHDRAW = 'withdraw';

    public static function moves(): array
    {
        return [
            self::PROMOTE => ['from' => [self::Incoming], 'to' => self::Current],
            self::REPLACE => ['from' => [self::Current], 'to' => self::Replaced],
            self::WITHDRAW => ['from' => [self::Current], 'to' => self::Withdrawn],
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Incoming => 'Not checked yet',
            self::Current => 'Current',
            self::Replaced => 'Replaced',
            self::Withdrawn => 'Withdrawn',
        };
    }
}
