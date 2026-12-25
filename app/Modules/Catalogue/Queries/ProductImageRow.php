<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Shared\Formats\Format;
use App\Modules\Shared\Uploads\UploadStatus;

/** One of a Product's photos as the console shows it. */
final class ProductImageRow
{
    public const UNCHECKED = 'We could not check this photo. Remove it and try again.';

    public const NOT_SENT = 'Not sent in full. If you are not sending it now, remove it and try again.';

    /**
     * @param  array<int, string>  $media  width => the SHA-256 of its derivative; empty until it is ready
     */
    public function __construct(
        public readonly string $id,
        public readonly string $fileName,
        public readonly int $bytes,
        public readonly UploadStatus $status,
        public readonly ?string $refusal,
        public readonly bool $isMain,
        public readonly array $media,
    ) {}

    public function isReady(): bool
    {
        return $this->status === UploadStatus::Ready;
    }

    /** "Checking", "Ready", the refusal, or what to do. */
    public function words(): string
    {
        return match ($this->status) {
            UploadStatus::Uploading => self::NOT_SENT,
            UploadStatus::Refused => (string) $this->refusal,
            UploadStatus::Unchecked => self::UNCHECKED,
            UploadStatus::Checking, UploadStatus::Ready => $this->status->label(),
        };
    }

    /** "2.1 MB", "340 KB". */
    public function sizeWords(): string
    {
        return self::sizeOf($this->bytes);
    }

    public static function sizeOf(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? Format::measure(rtrim(rtrim(number_format($bytes / 1024 / 1024, 1, '.', ''), '0'), '.'), 'MB')
            : Format::measure((string) max(1, (int) round($bytes / 1024)), 'KB');
    }
}
