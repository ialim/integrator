<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Shared\Providers\ProviderErrored;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\Uploads;
use App\Modules\Shared\Uploads\UploadStatus;
use App\Modules\Shared\Uploads\UploadStorage;

/**
 * Where checked papers are kept (AD-14): one private object per upload under
 * evidence/, written once. A version on file is never overwritten or
 * deleted. Storage cannot be called inside the transaction that puts a
 * version on file, so its bytes are stored just before; when that version
 * then never comes to be, {@see self::takeBackUnlessOnFile()} removes them.
 */
final class PaperEvidence
{
    public const PREFIX = 'evidence/supplier-papers/';

    public function __construct(private readonly UploadStorage $storage, private readonly Uploads $uploads) {}

    /** The server's own key: it says nothing of the Supplier or the file. */
    public static function key(string $uploadId): string
    {
        return self::PREFIX.$uploadId;
    }

    /**
     * Stores a paper that passed, and reads it back: what is recorded is what
     * is stored, also when an earlier run of the check, cut off since, stored it.
     *
     * @throws ProviderFailure when storage gives no answer
     */
    public function store(string $uploadId, string $bytes, string $contentType): CheckedPaper
    {
        $this->storage->putOnce(self::key($uploadId), $bytes, $contentType);
        $stored = $this->storage->read(self::key($uploadId)) ?? throw new ProviderErrored('The stored paper is not in storage.');

        return new CheckedPaper(hash('sha256', $stored), strlen($stored), $contentType);
    }

    /**
     * Leaves nothing stored of an upload that ended without a version:
     * refused, unchecked or let go of. Those ends are final, so nothing can
     * put it on file afterwards. Any other upload is left alone.
     *
     * @throws ProviderFailure when storage gives no answer
     */
    public function takeBackUnlessOnFile(string $uploadId): void
    {
        $upload = $this->uploads->find($uploadId);
        $ended = $upload === null || $upload->discarded || in_array($upload->status, [UploadStatus::Refused, UploadStatus::Unchecked], true);

        if ($ended && ! SupplierPaper::query()->where('upload_id', $uploadId)->whereNotNull('version')->exists()) {
            $this->storage->takeBack(self::key($uploadId));
        }
    }

    /**
     * An address that opens the version for 5 minutes. Only to be redirected to.
     *
     * @throws ProviderFailure when storage is not set up
     */
    public function openUrl(string $uploadId, string $contentType, string $fileName): string
    {
        return $this->storage->readUrl(self::key($uploadId), $contentType, $fileName);
    }
}
