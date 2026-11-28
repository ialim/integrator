<?php

namespace App\Modules\Catalogue\Locks;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Shared\Locks\LockAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Locks Products' rows (the `product` aggregate root, which also covers the
 * Product's Supplier Costs) until the Action's transaction ends, in
 * ascending id order. Every Product write takes it, after LockProductRange
 * on any range the Product joins or leaves.
 */
final class LockProduct extends LockAction
{
    public const ROOT = 'product';

    public static function root(): string
    {
        return self::ROOT;
    }

    protected function table(): string
    {
        return (new Product)->getTable();
    }

    /**
     * @throws ModelNotFoundException when a Product does not exist
     */
    public function handle(string ...$ids): void
    {
        $this->lockRows(array_values($ids));
    }
}
