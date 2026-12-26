<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Shared\Uploads\UploadStatus;

/** A paper's upload as its intent answers it: where each part goes. No addresses once it is no longer being sent. */
final class PaperUploadIntent
{
    /**
     * @param  list<string>  $urls  a presigned address for each part, in order
     */
    public function __construct(
        public readonly string $paperId,
        /** The paper's type and name, as its row says them. */
        public readonly string $label,
        public readonly UploadStatus $status,
        public readonly array $urls,
        public readonly int $partBytes,
    ) {}
}
