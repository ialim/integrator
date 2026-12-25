<?php

namespace App\Modules\Catalogue\Images;

use App\Modules\Catalogue\Actions\SettleProductImage;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The queued check of one photo, dispatched once its completion commits and
 * safe to run twice: it starts only from checking, and its verdict is
 * recorded only from checking, under the Product's lock.
 *
 * A refusal is a verdict. A scanner or storage failure is not: it is tried
 * again, and after the last try the photo is recorded as unchecked. Nothing
 * here logs the file's name or an exception's words.
 */
final class CheckProductPhoto implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Below the queue's retry_after (90), so no second worker starts it while one still runs.
     * A run that times out is tried again like any failure; after the last, failed() ends it unchecked.
     */
    public int $timeout = 75;

    /** Seconds before the second try, and before the third. */
    private const WAIT = [10, 30];

    public function __construct(public readonly string $uploadId) {}

    public function handle(Uploads $uploads, PhotoChecker $checker, SettleProductImage $settle, ClearUpload $clear): void
    {
        $upload = $uploads->find($this->uploadId);

        if ($upload === null || $upload->discarded || $upload->status !== UploadStatus::Checking) {
            return;
        }

        try {
            $media = $checker->check($upload->storageKey);
            $settled = $settle->handle($this->uploadId, UploadStatus::PROMOTE, media: $media);
        } catch (PhotoRefused $e) {
            $settled = $settle->handle($this->uploadId, UploadStatus::REFUSE, refusal: $e->getMessage());
        } catch (Throwable $e) {
            $attempt = $this->attempts();
            Log::warning('catalogue.photo_check_failed', [
                'upload_id' => $this->uploadId,
                'attempt' => $attempt,
                'error' => $e::class.($e instanceof ProviderFailure ? ': '.$e->getMessage() : ''),
            ]);

            if ($attempt < $this->tries) {
                $this->release(self::WAIT[$attempt - 1] ?? 30);

                return;
            }

            $settled = $settle->handle($this->uploadId, UploadStatus::GIVE_UP);
        }

        if ($settled) {
            $clear->handle($this->uploadId);
        }
    }

    /** A run that timed out, or a worker that died: no verdict either. */
    public function failed(?Throwable $e): void
    {
        if (app(SettleProductImage::class)->handle($this->uploadId, UploadStatus::GIVE_UP)) {
            app(ClearUpload::class)->handle($this->uploadId);
        }
    }
}
