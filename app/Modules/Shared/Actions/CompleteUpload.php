<?php

namespace App\Modules\Shared\Actions;

use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\UploadStatus;

/**
 * Moves an upload whose parts are all in storage to checking, with the size
 * storage gave. Nested in the module's completion Action, which holds the
 * upload's lock and queues the check once it commits.
 */
#[NeedsNoCapability('Nested inside the module\'s completion Action, which has already checked its actor and whose upload it is')]
final class CompleteUpload extends Action
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @throws TransitionRefused when it is not being sent
     */
    public function handle(string $uploadId, int $size): UploadRecord
    {
        return $this->transaction(function () use ($uploadId, $size): UploadRecord {
            $this->assertLocked(LockUpload::ROOT, $uploadId);
            $upload = Upload::query()->findOrFail($uploadId);
            $this->move($upload, 'status', UploadStatus::CHECK);
            $upload->forceFill(['size' => $size, 'checking_at' => $this->clock->now()])->save();

            return UploadRecord::of($upload);
        });
    }
}
