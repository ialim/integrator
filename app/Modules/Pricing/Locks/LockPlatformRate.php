<?php

namespace App\Modules\Pricing\Locks;

use App\Modules\Pricing\Models\PlatformRate;
use App\Modules\Shared\Locks\LockAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Locks the Platform Rate's one row (the `platform_rate` aggregate root),
 * and with it the version in force, until the Action's transaction ends.
 */
final class LockPlatformRate extends LockAction
{
    public const ROOT = 'platform_rate';

    public static function root(): string
    {
        return self::ROOT;
    }

    protected function table(): string
    {
        return (new PlatformRate)->getTable();
    }

    /**
     * @throws ModelNotFoundException when the row does not exist
     */
    public function handle(string $id): void
    {
        $this->lockRows([$id]);
    }
}
