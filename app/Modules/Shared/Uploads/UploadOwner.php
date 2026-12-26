<?php

namespace App\Modules\Shared\Uploads;

use App\Modules\Shared\Providers\ProviderFailure;

/**
 * What a module that takes uploads answers for its purpose, declared in
 * {@see UploadPurposes}: the clean-up asks it to let go of an abandoned
 * upload, to take back what it stored of one that ended without being kept,
 * and to check again one whose check never finished.
 */
interface UploadOwner
{
    /**
     * Removes the module's record of an upload nobody completed, through its
     * own Action, which re-reads the deadline under lock and discards the
     * upload.
     */
    public function abandon(string $uploadId): void;

    /**
     * Takes back what the module itself stored of an upload that ended
     * without being kept; nothing for one that was. Asked before the upload
     * is cleared, and again every hour while it fails.
     *
     * @throws ProviderFailure when storage gives no answer
     */
    public function takeBack(string $uploadId): void;

    /** Queues the check of an upload again. */
    public function check(string $uploadId): void;
}
