<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Catalogue\Actions\AbandonSupplierPaper;
use App\Modules\Shared\Uploads\UploadOwner;

/** Supplier papers, to the kernel's upload clean-up. */
final class SupplierPaperUploads implements UploadOwner
{
    public const PURPOSE = 'catalogue.supplier_paper';

    public function __construct(private readonly AbandonSupplierPaper $abandon, private readonly PaperEvidence $evidence) {}

    public function abandon(string $uploadId): void
    {
        $this->abandon->handle($uploadId);
    }

    public function takeBack(string $uploadId): void
    {
        $this->evidence->takeBackUnlessOnFile($uploadId);
    }

    public function check(string $uploadId): void
    {
        CheckSupplierPaper::dispatch($uploadId)->afterCommit();
    }
}
