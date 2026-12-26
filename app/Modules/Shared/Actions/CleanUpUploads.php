<?php

namespace App\Modules\Shared\Actions;

use App\Modules\Shared\Capabilities\NeedsNoCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Uploads\UploadPurposes;
use App\Modules\Shared\Uploads\UploadStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The scheduled clean-up of uploads (AD-14), safe to run twice. An upload
 * not completed {@see self::ABANDONED_AFTER_HOURS} hours after it started is
 * let go of by the module that owns it, aborted in storage, and its row
 * removed. Anything settled or discarded that storage still holds is cleared
 * again. A check that has not finished {@see self::CHECK_AGAIN_MINUTES}
 * minutes after it was queued (a worker died, or the queue was lost) is
 * queued again. One upload's failure never stops the others.
 */
#[NeedsNoCapability('A system job: the scheduled clean-up of uploads; there is no staff actor')]
final class CleanUpUploads
{
    public const ABANDONED_AFTER_HOURS = 24;

    public const CHECK_AGAIN_MINUTES = 60;

    private const BATCH = 200;

    public function __construct(
        private readonly Clock $clock,
        private readonly UploadPurposes $purposes,
        private readonly ClearUpload $clear,
    ) {}

    /** The moment an upload must have started after, not to be abandoned. */
    public static function abandonedSince(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subHours(self::ABANDONED_AFTER_HOURS);
    }

    /**
     * @return array{abandoned: int, cleared: int, checked_again: int}
     */
    public function handle(): array
    {
        $now = $this->clock->now();
        $done = ['abandoned' => 0, 'cleared' => 0, 'checked_again' => 0];

        $abandoned = Upload::query()
            ->whereNull('discarded_at')
            ->where('status', UploadStatus::Uploading->value)
            ->where('upload_started_at', '<=', self::abandonedSince($now));

        foreach ($this->batch($abandoned) as $upload) {
            $done['abandoned'] += $this->attempt($upload, function (Upload $upload): bool {
                $this->purposes->ownerOf($upload->purpose)?->abandon($upload->id);

                return $this->clear->handle($upload->id, forget: true);
            });
        }

        $toClear = Upload::query()
            ->whereNull('object_cleared_at')
            ->where(fn (Builder $query) => $query
                ->where('discarded_at', '<=', $now->subMinutes(ClearUpload::GRACE_MINUTES))
                ->orWhere(fn (Builder $settled) => $settled->whereNull('discarded_at')->whereNotNull('settled_at')));

        foreach ($this->batch($toClear) as $upload) {
            $done['cleared'] += $this->attempt($upload, function (Upload $upload): bool {
                // First: clearing marks the row done, or deletes it, and with it the chance to try again.
                $this->purposes->ownerOf($upload->purpose)?->takeBack($upload->id);

                return $this->clear->handle($upload->id);
            });
        }

        $unfinished = Upload::query()
            ->whereNull('discarded_at')
            ->where('status', UploadStatus::Checking->value)
            ->where('checking_at', '<=', $now->subMinutes(self::CHECK_AGAIN_MINUTES));

        foreach ($this->batch($unfinished) as $upload) {
            $done['checked_again'] += $this->attempt($upload, function (Upload $upload): bool {
                $owner = $this->purposes->ownerOf($upload->purpose);
                $owner?->check($upload->id);

                return $owner !== null;
            });
        }

        return $done;
    }

    /**
     * @param  Builder<Upload>  $query
     * @return list<Upload>
     */
    private function batch(Builder $query): array
    {
        return array_values($query->orderBy('upload_started_at')->orderBy('id')->limit(self::BATCH)->get()->all());
    }

    /**
     * @param  \Closure(Upload): bool  $work
     */
    private function attempt(Upload $upload, \Closure $work): int
    {
        try {
            return $work($upload) ? 1 : 0;
        } catch (Throwable $e) {
            Log::warning('uploads.clean_up_failed', ['upload_id' => $upload->id, 'error' => $e::class]);

            return 0;
        }
    }
}
