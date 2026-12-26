<?php

namespace App\Modules\Catalogue\Papers;

/** A paper that passed its checks, as stored: what its version records of the bytes. */
final class CheckedPaper
{
    public const PDF = 'application/pdf';

    public const JPEG = 'image/jpeg';

    public const PNG = 'image/png';

    public function __construct(
        public readonly string $sha256,
        public readonly int $bytes,
        public readonly string $contentType,
    ) {}
}
