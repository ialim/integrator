<?php

namespace App\Modules\Shared\Locks;

/**
 * The fixed global order in which Actions lock aggregate roots (AD-4). An
 * Action locks every root it changes up front, earlier roots in this list
 * before later ones and, within one root, rows in ascending id order, so two
 * Actions can never wait on each other's locks. Each new root takes its place
 * here when its module's `Lock{Root}` action arrives.
 */
final class LockOrder
{
    public const ROOTS = [
        'staff_member',
        // Catalogue: a range, and with it Pricing's markup for the range.
        'product_range',
        // Pricing: the margin floor and later settings.
        'pricing_setting',
        // Pricing: the Platform Rate's one row, and with it the version in force.
        'platform_rate',
        // Catalogue: a Supplier, then the onboarding checklist's settings it is approved against.
        'supplier',
        'onboarding_setting',
        // Catalogue: a Product and its Supplier Costs, after the range it is added to or moves between.
        'product',
        // Staff: a change waiting for a second person, after every root such a change can touch.
        'pending_approval',
        // Shared: an upload, always after the record it belongs to.
        'upload',
    ];

    public static function rank(string $root): int
    {
        $rank = array_search($root, self::ROOTS, true);

        if ($rank === false) {
            throw new \LogicException("The lock root [{$root}] is not in the fixed lock order; add it to ".self::class.'::ROOTS.');
        }

        return $rank;
    }
}
