<?php

namespace App\Modules\Shared\Uploads;

use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Models\Upload;
use Carbon\CarbonImmutable;

/**
 * One upload as modules read it. The file name is what the person called it:
 * shown back on screens, never logged.
 */
final class UploadRecord
{
    public function __construct(
        public readonly string $id,
        public readonly string $purpose,
        public readonly string $ownerType,
        public readonly string $ownerId,
        public readonly string $storageKey,
        public readonly ?string $multipartId,
        public readonly string $fileName,
        public readonly int $declaredSize,
        public readonly ?int $size,
        public readonly UploadStatus $status,
        public readonly ?string $refusal,
        public readonly CarbonImmutable $startedAt,
        public readonly bool $discarded,
    ) {}

    public static function of(Upload $upload): self
    {
        return new self(
            $upload->id,
            $upload->purpose,
            $upload->owner_type,
            $upload->owner_id,
            $upload->storage_key,
            $upload->multipart_id,
            $upload->file_name,
            $upload->declared_size,
            $upload->size,
            $upload->status,
            $upload->refusal,
            $upload->upload_started_at,
            $upload->discarded_at !== null,
        );
    }

    public function isOwnedBy(Actor $actor): bool
    {
        return $actor->type === $this->ownerType && $actor->id === $this->ownerId;
    }

    /** How many parts the file is sent in. An empty file is still one part. */
    public function partCount(): int
    {
        return max(1, (int) ceil($this->declaredSize / UploadStorage::PART_BYTES));
    }
}
