<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Catalogue\Actions\SettleSupplierPaper;
use App\Modules\Shared\Actions\ClearUpload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The queued check of one Supplier paper, dispatched once its completion
 * commits and safe to run twice: it starts only from checking, and its
 * verdict is recorded only from checking, under the Supplier's lock.
 *
 * A refusal is a verdict. A scanner or storage failure is not: it is tried
 * again, and after the last try the paper is recorded as unchecked. Whatever
 * the end, bytes stored for a version that never came to be are taken back.
 * Nothing here logs the file's name or an exception's words.
 */
final class CheckSupplierPaper implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Below the queue's retry_after (90), so no second worker starts it while one still runs. */
    public int $timeout = 75;

    /** Seconds before the second try, and before the third. */
    private const WAIT = [10, 30];

    public function __construct(public readonly string $uploadId) {}

    public function handle(Uploads $uploads, PaperChecker $checker, SettleSupplierPaper $settle, ClearUpload $clear, PaperEvidence $evidence): void
    {
        $upload = $uploads->find($this->uploadId);

        // Settled, or let go of, perhaps while an earlier run was storing it.
        if ($upload === null || $upload->discarded || $upload->status !== UploadStatus::Checking) {
            $this->finish($evidence, $clear);

            return;
        }

        try {
            $settle->handle($this->uploadId, UploadStatus::PROMOTE, checked: $checker->check($upload));
        } catch (PaperRefused $e) {
            $settle->handle($this->uploadId, UploadStatus::REFUSE, refusal: $e->getMessage());
        } catch (Throwable $e) {
            $this->warn('catalogue.paper_check_failed', $e);

            if ($this->tryAgain()) {
                return;
            }

            $settle->handle($this->uploadId, UploadStatus::GIVE_UP);
        }

        $this->finish($evidence, $clear);
    }

    /** A run that timed out, or a worker that died: no verdict either. */
    public function failed(?Throwable $e): void
    {
        app(SettleSupplierPaper::class)->handle($this->uploadId, UploadStatus::GIVE_UP);
        $this->takeBackAndClear(app(PaperEvidence::class), app(ClearUpload::class));
    }

    private function finish(PaperEvidence $evidence, ClearUpload $clear): void
    {
        if (! $this->takeBackAndClear($evidence, $clear)) {
            $this->tryAgain();
        }
    }

    /**
     * Whether nothing stored was left behind. Quarantine is cleared only
     * then: until it is, the hourly clean-up keeps trying both.
     */
    private function takeBackAndClear(PaperEvidence $evidence, ClearUpload $clear): bool
    {
        try {
            $evidence->takeBackUnlessOnFile($this->uploadId);
        } catch (ProviderFailure $e) {
            $this->warn('catalogue.paper_take_back_failed', $e);

            return false;
        }

        $clear->handle($this->uploadId);

        return true;
    }

    /** Puts the job back for another try; false when this was the last. */
    private function tryAgain(): bool
    {
        $attempt = $this->attempts();

        if ($attempt >= $this->tries) {
            return false;
        }

        $this->release(self::WAIT[$attempt - 1] ?? 30);

        return true;
    }

    private function warn(string $what, Throwable $e): void
    {
        Log::warning($what, [
            'upload_id' => $this->uploadId,
            'attempt' => $this->attempts(),
            'error' => $e::class.($e instanceof ProviderFailure ? ': '.$e->getMessage() : ''),
        ]);
    }
}
