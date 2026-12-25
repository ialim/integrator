<?php

namespace App\Modules\Shared\Uploads;

/**
 * What a module that takes uploads answers for its purpose, declared in
 * {@see UploadPurposes}: the clean-up asks it to let go of an abandoned
 * upload, and to check again one whose check never finished.
 */
interface UploadOwner
{
    /**
     * Removes the module's record of an upload nobody completed, through its
     * own Action, which re-reads the deadline under lock and discards the
     * upload.
     */
    public function abandon(string $uploadId): void;

    /** Queues the check of an upload again. */
    public function check(string $uploadId): void;
}
