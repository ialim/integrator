<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\Papers\CheckedPaper;
use App\Modules\Catalogue\Papers\PaperType;
use Illuminate\Support\Str;

/**
 * One version of a Supplier's paper on file, as the console shows it, every
 * state and date in words. Staff-only.
 */
final class SupplierPaperRow
{
    public function __construct(
        public readonly string $id,
        public readonly string $uploadId,
        public readonly PaperType $type,
        public readonly ?string $name,
        public readonly string $label,
        public readonly int $version,
        public readonly bool $isCurrent,
        public readonly bool $isExpired,
        /** "Current", "Expired", "Replaced by … on …", "Withdrawn by … on …". */
        public readonly string $status,
        public readonly ?string $withdrawnReason,
        public readonly ?string $signed,
        public readonly ?string $expires,
        /** "Added by Musa Ops on Sat 26 Dec, 9:00 am". */
        public readonly string $added,
        public readonly string $contentType,
        public readonly int $bytes,
    ) {}

    /** "PDF, 340 KB". */
    public function fileWords(): string
    {
        return strtoupper($this->extension()).', '.ProductImageRow::sizeOf($this->bytes);
    }

    /** What the opened file is called: "cac-certificate-v2.pdf". Never its uploader's name for it. */
    public function openName(): string
    {
        return Str::slug($this->label)."-v{$this->version}.{$this->extension()}";
    }

    private function extension(): string
    {
        return match ($this->contentType) {
            CheckedPaper::PNG => 'png',
            CheckedPaper::JPEG => 'jpg',
            default => 'pdf',
        };
    }
}
