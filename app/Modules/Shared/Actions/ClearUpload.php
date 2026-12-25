<?php

namespace App\Modules\Shared\Actions;

use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Shared\Uploads\UploadStorage;
use Illuminate\Support\Facades\Log;

/**
 * Takes a settled or discarded upload out of quarantine, outside any
 * transaction, and then records that it is gone. When storage does not
 * answer, the scheduled clean-up tries again.
 *
 * A discarded upload's row goes too, but only once it has been discarded for
 * {@see self::GRACE_MINUTES}: a completion running at the moment it was
 * removed may still put its object together, and clears it itself or is
 * cleared here.
 */
#[NeedsNoCapability('A system clean-up of uploads already settled or discarded by an Action that checked its actor')]
final class ClearUpload extends Action
{
    public const GRACE_MINUTES = 60;

    public function __construct(private readonly Clock $clock, private readonly UploadStorage $storage) {}

    /** Whether nothing of it is left in quarantine. */
    public function handle(string $uploadId, bool $forget = false): bool
    {
        $upload = Upload::query()->find($uploadId);

        if ($upload === null) {
            return true;
        }

        if (! self::isFinished($upload)) {
            return false;
        }

        try {
            $this->storage->clear($upload->storage_key, $upload->multipart_id);
        } catch (ProviderFailure $e) {
            Log::warning('uploads.clear_failed', ['upload_id' => $uploadId, 'error' => $e->getMessage()]);

            return false;
        }

        $this->transaction(function () use ($uploadId, $forget): void {
            $current = Upload::query()->find($uploadId);

            if ($current === null) {
                return;
            }

            app(LockUpload::class)->handle($uploadId);
            $current = Upload::query()->findOrFail($uploadId);

            if ($current->discarded_at !== null) {
                if ($forget || $current->discarded_at->addMinutes(self::GRACE_MINUTES) <= $this->clock->now()) {
                    $current->delete();
                }

                return;
            }

            if (self::isFinished($current)) {
                $current->forceFill(['object_cleared_at' => $this->clock->now()])->save();
            }
        });

        return true;
    }

    private static function isFinished(Upload $upload): bool
    {
        return $upload->discarded_at !== null
            || in_array($upload->status, [UploadStatus::Ready, UploadStatus::Refused, UploadStatus::Unchecked], true);
    }
}
