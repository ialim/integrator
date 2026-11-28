<?php

namespace App\Modules\Catalogue\StatusTables;

use App\Modules\Shared\StatusTables\StatusTable;

/**
 * A Product's states and the moves between them (AD-4). Only Draft for now:
 * a draft takes edits and Supplier Costs and stays a draft. Story 2.4 adds
 * going live, discontinuing and the quarantine flag.
 */
enum ProductStatus: string implements StatusTable
{
    case Draft = 'draft';

    public static function moves(): array
    {
        return [
            'edit' => ['from' => [self::Draft], 'to' => self::Draft],
        ];
    }

    /** A new Product's state. */
    public static function initial(): self
    {
        return self::Draft;
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
        };
    }
}
