<?php

namespace App\Modules\Catalogue\Uploads;

use App\Modules\Shared\Actions\AttachMultipartUpload;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Locks\LockUpload;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Shared\Uploads\UploadStorage;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The steps of a staged upload (AD-14) that Product photos and Supplier
 * papers share: opening it in storage, putting its parts together, and
 * whether its sender may stop it. The Actions keep the rules and the words.
 */
final class StagedUploads
{
    public function __construct(
        private readonly Uploads $uploads,
        private readonly UploadStorage $storage,
        private readonly AttachMultipartUpload $attach,
    ) {}

    /**
     * Starts the multipart upload in storage, once the intent has committed,
     * unless it was started before. Null when the upload was let go of.
     *
     * @throws ProviderFailure when storage gives no answer
     */
    public function open(UploadRecord $upload): ?UploadRecord
    {
        if ($upload->status !== UploadStatus::Uploading || $upload->multipartId !== null) {
            return $upload;
        }

        $multipartId = $this->storage->startMultipart($upload->storageKey);
        $attached = $this->attach->handle($upload->id, $multipartId);

        // Another answer to the same key got there first, or the file was removed or sent meanwhile:
        // only this call's own multipart upload goes, never what the key holds for the winner.
        if ($attached?->multipartId !== $multipartId) {
            $this->storage->abort($upload->storageKey, $multipartId);
        }

        $upload = $attached ?? $this->uploads->find($upload->id);

        return $upload === null || $upload->discarded ? null : $upload;
    }

    /**
     * Where each part goes, in order; none once it is no longer being sent.
     *
     * @return list<string>
     */
    public function partUrls(UploadRecord $upload): array
    {
        return $upload->status === UploadStatus::Uploading && $upload->multipartId !== null
            ? $this->storage->partUrls($upload->storageKey, $upload->multipartId, $upload->partCount())
            : [];
    }

    /**
     * Puts the parts in storage together. Answers their size, and whether it
     * is over the limit (then they are left apart); null when they did not
     * all arrive.
     *
     * @return ?array{0: int, 1: bool}
     *
     * @throws ProviderFailure when storage gives no answer
     */
    public function gather(UploadRecord $upload, int $maxBytes): ?array
    {
        $parts = $upload->multipartId === null ? [] : $this->storage->parts($upload->storageKey, $upload->multipartId);

        // Storage no longer knows the parts: an earlier completion put them together, and was cut off.
        if ($parts === null) {
            $size = $this->storage->size($upload->storageKey);

            return $size === null ? null : [$size, $size > $maxBytes];
        }

        // A part missing, or numbered out of order: nothing is put together, and the parts can be sent again.
        $numbers = array_column($parts, 'number');
        sort($numbers);

        if (count($parts) < $upload->partCount() || $numbers !== range(1, count($parts))) {
            return null;
        }

        $size = array_sum(array_column($parts, 'size'));

        if ($size > $maxBytes) {
            return [$size, true];
        }

        $this->storage->complete($upload->storageKey, (string) $upload->multipartId, $parts);

        return [$size, false];
    }

    /**
     * Locks the upload, inside the calling Action's transaction; answers
     * whether $owner may still stop it, which is while it is sent or checked.
     *
     * @throws ModelNotFoundException when the upload is someone else's
     */
    public function lockToStop(string $uploadId, Actor $owner): bool
    {
        app(LockUpload::class)->handle($uploadId);
        $upload = $this->uploads->find($uploadId);

        if ($upload === null || ! $upload->isOwnedBy($owner)) {
            throw new ModelNotFoundException;
        }

        return ! $upload->discarded && in_array($upload->status, [UploadStatus::Uploading, UploadStatus::Checking], true);
    }
}
