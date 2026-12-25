<?php

namespace App\Modules\Shared\Actions;

use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Uploads\UploadRecord;

/**
 * Marks an upload as let go of, when the record it belongs to is removed.
 * Its check then promotes nothing, and the clean-up takes what is left of it
 * out of storage, then the row. Nested in the module's removing Action.
 */
#[NeedsNoCapability('Nested inside the module\'s removing Action, which has already checked its actor')]
final class DiscardUpload extends Action
{
    public function __construct(private readonly Clock $clock) {}

    public function handle(string $uploadId): UploadRecord
    {
        return $this->transaction(function () use ($uploadId): UploadRecord {
            $this->assertLocked(LockUpload::ROOT, $uploadId);
            $upload = Upload::query()->findOrFail($uploadId);
            // Cleared again by the clean-up even if it was before: a completion may have landed in between.
            $upload->forceFill(['discarded_at' => $this->clock->now(), 'object_cleared_at' => null])->save();

            return UploadRecord::of($upload);
        });
    }
}
