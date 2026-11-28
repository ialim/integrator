<?php

namespace App\Modules\Catalogue\StatusTables;

use App\Modules\Shared\StatusTables\StatusTable;

/**
 * A Product's states and the moves between them (AD-4): Draft, then Active
 * once every "Before it can go live" line is Clear, then Discontinued, which
 * is final (a replacement is a new Product with a new SKU).
 *
 * An edit is allowed on a draft and on an active Product and ends in the
 * state it started from, so it is declared once per state. Quarantine is a
 * flag on an active Product, not a state: setting and clearing it are moves
 * from Active to Active, so only an active Product is offered them.
 */
enum ProductStatus: string implements StatusTable
{
    case Draft = 'draft';
    case Active = 'active';
    case Discontinued = 'discontinued';

    public const EDIT = 'edit';

    public const EDIT_ACTIVE = 'edit_active';

    public const ACTIVATE = 'activate';

    public const DISCONTINUE = 'discontinue';

    public const QUARANTINE = 'quarantine';

    public const RELEASE = 'release';

    /** The lifecycle moves a person asks for by name on a Product's page, in the order they are offered. */
    public const LIFECYCLE = [self::ACTIVATE, self::QUARANTINE, self::RELEASE, self::DISCONTINUE];

    public static function moves(): array
    {
        return [
            self::EDIT => ['from' => [self::Draft], 'to' => self::Draft],
            self::EDIT_ACTIVE => ['from' => [self::Active], 'to' => self::Active],
            self::ACTIVATE => ['from' => [self::Draft], 'to' => self::Active],
            self::DISCONTINUE => ['from' => [self::Active], 'to' => self::Discontinued],
            self::QUARANTINE => ['from' => [self::Active], 'to' => self::Active],
            self::RELEASE => ['from' => [self::Active], 'to' => self::Active],
        ];
    }

    /** A new Product's state. */
    public static function initial(): self
    {
        return self::Draft;
    }

    /**
     * The lifecycle moves the table allows from this state, in the order they are offered.
     *
     * @return list<string>
     */
    public function lifecycleMoves(): array
    {
        $moves = self::moves();

        return array_values(array_filter(self::LIFECYCLE, fn (string $move): bool => in_array($this, $moves[$move]['from'], true)));
    }

    /** The edit move for this state, or null when it takes no edits (Discontinued). */
    public function editMove(): ?string
    {
        return match ($this) {
            self::Draft => self::EDIT,
            self::Active => self::EDIT_ACTIVE,
            self::Discontinued => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Active => 'Active',
            self::Discontinued => 'Discontinued',
        };
    }
}
