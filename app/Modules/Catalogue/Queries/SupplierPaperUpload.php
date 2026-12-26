<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Shared\Uploads\UploadStatus;

/** A paper on its way to a Supplier's file, or refused on the way, as those who may add papers see it. */
final class SupplierPaperUpload
{
    public const UNCHECKED = 'We could not check this paper. Upload it again.';

    public const NOT_SENT = 'Not sent in full. If you are not sending it now, stop it and upload it again.';

    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $fileName,
        public readonly int $bytes,
        public readonly UploadStatus $status,
        public readonly ?string $refusal,
        public readonly string $addedBy,
        public readonly string $addedByName,
    ) {}

    public function isOver(): bool
    {
        return in_array($this->status, [UploadStatus::Refused, UploadStatus::Unchecked], true);
    }

    /** "Checking", the refusal, or what to do. */
    public function words(string $viewerId): string
    {
        return match ($this->status) {
            UploadStatus::Uploading => $this->addedBy === $viewerId ? self::NOT_SENT : "Being sent by {$this->addedByName}",
            UploadStatus::Refused => (string) $this->refusal,
            UploadStatus::Unchecked => self::UNCHECKED,
            UploadStatus::Checking, UploadStatus::Ready => $this->status->label(),
        };
    }
}
