<?php

namespace App\Modules\Shared\Actions;

use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\UploadStatus;

/**
 * Keeps the id of the multipart upload started in storage for an upload.
 * The first one kept stays: a caller handed back another id than its own
 * lost a race, and clears its own.
 */
#[NeedsNoCapability('Runs after the module\'s intent Action, which has already checked its actor; it only keeps storage\'s id')]
final class AttachMultipartUpload extends Action
{
    /** The upload as it stands, or null when it is gone or no longer being sent. */
    public function handle(string $uploadId, string $multipartId): ?UploadRecord
    {
        return $this->transaction(function () use ($uploadId, $multipartId): ?UploadRecord {
            if (! Upload::query()->whereKey($uploadId)->exists()) {
                return null;
            }

            app(LockUpload::class)->handle($uploadId);
            $upload = Upload::query()->findOrFail($uploadId);

            if ($upload->status !== UploadStatus::Uploading || $upload->discarded_at !== null) {
                return null;
            }

            if ($upload->multipart_id === null) {
                $upload->forceFill(['multipart_id' => $multipartId])->save();
            }

            return UploadRecord::of($upload);
        });
    }
}
