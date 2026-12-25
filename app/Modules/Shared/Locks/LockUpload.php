<?php

namespace App\Modules\Shared\Locks;

use App\Modules\Shared\Models\Upload;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Locks uploads' rows (the `upload` aggregate root) until the Action's
 * transaction ends, in ascending id order: last, after the record an upload
 * belongs to.
 */
final class LockUpload extends LockAction
{
    public const ROOT = 'upload';

    public static function root(): string
    {
        return self::ROOT;
    }

    protected function table(): string
    {
        return (new Upload)->getTable();
    }

    /**
     * @throws ModelNotFoundException when an upload does not exist
     */
    public function handle(string ...$ids): void
    {
        $this->lockRows(array_values($ids));
    }
}
