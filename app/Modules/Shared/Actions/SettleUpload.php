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
 * Ends an upload's check: ready, refused with the sentence saying why, or
 * unchecked when the check could not be made. Nested in the module's own
 * Action, which holds the upload's lock.
 */
#[NeedsNoCapability('Nested inside the module\'s settling Action, run by the queued check; there is no staff actor')]
final class SettleUpload extends Action
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  string  $move  one of PROMOTE, REFUSE (with its sentence) or GIVE_UP
     *
     * @throws TransitionRefused when it is not being checked
     */
    public function handle(string $uploadId, string $move, ?string $refusal = null): UploadRecord
    {
        return $this->transaction(function () use ($uploadId, $move, $refusal): UploadRecord {
            $this->assertLocked(LockUpload::ROOT, $uploadId);
            $upload = Upload::query()->findOrFail($uploadId);
            $this->move($upload, 'status', $move);
            $upload->forceFill(['refusal' => $move === UploadStatus::REFUSE ? $refusal : null, 'settled_at' => $this->clock->now()])->save();

            return UploadRecord::of($upload);
        });
    }
}
