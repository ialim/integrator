<?php

namespace App\Modules\Catalogue\Papers;

use App\Modules\Catalogue\Actions\SupplierPaperAction;
use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Contracts\ScanVerdict;
use App\Modules\Catalogue\Images\PhotoHeader;
use App\Modules\Catalogue\Images\PhotoProcessor;
use App\Modules\Catalogue\Images\PhotoRefused;
use App\Modules\Catalogue\Images\PhotoType;
use App\Modules\Shared\Providers\ProviderErrored;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\UploadRecord;
use App\Modules\Shared\Uploads\UploadStorage;

/**
 * A quarantined paper's checks, in order: its size in storage; what its
 * bytes say it is; a picture's width and height; the scan; then that it is
 * whole. A PDF is kept byte for byte, because it may be signed; one with a
 * password is refused. A picture is decoded whole, must not be blank, and is
 * kept upright at full size without its metadata, a HEIC as a JPEG. Runs
 * outside any transaction, and changes no record.
 */
final class PaperChecker
{
    /** How far from the end a PDF's closing marker may be: some writers add a few bytes after it. */
    private const PDF_TAIL = 1024;

    public function __construct(
        private readonly UploadStorage $storage,
        private readonly FileScanner $scanner,
        private readonly PhotoProcessor $processor,
        private readonly PaperEvidence $evidence,
    ) {}

    /**
     * @throws PaperRefused with the sentence its row keeps
     * @throws ProviderFailure when storage or the scanner gives no answer
     */
    public function check(UploadRecord $upload): CheckedPaper
    {
        $size = $this->storage->size($upload->storageKey) ?? throw new ProviderErrored('The quarantined file is not in storage.');

        if ($size > SupplierPaperAction::MAX_BYTES) {
            throw new PaperRefused(PaperRefused::TOO_BIG);
        }

        if ($size === 0) {
            throw new PaperRefused(PaperRefused::BLANK);
        }

        $path = tempnam(sys_get_temp_dir(), 'paper');

        if ($path === false) {
            throw new ProviderErrored('There is nowhere to put the file while it is checked.');
        }

        try {
            $this->storage->download($upload->storageKey, $path);
            $bytes = (string) file_get_contents($path);

            if (str_starts_with($bytes, '%PDF-')) {
                $this->checkPdf($bytes, $path);

                return $this->evidence->store($upload->id, $bytes, CheckedPaper::PDF);
            }

            try {
                [$picture, $contentType] = $this->picture($bytes, $path);
            } catch (PhotoRefused $e) {
                throw PaperRefused::from($e);
            }

            return $this->evidence->store($upload->id, $picture, $contentType);
        } finally {
            @unlink($path);
        }
    }

    private function checkPdf(string $bytes, string $path): void
    {
        $this->scan($path);

        if (! str_contains(substr($bytes, -self::PDF_TAIL), '%%EOF')) {
            throw new PaperRefused(PaperRefused::DAMAGED);
        }

        // The key in a PDF's trailer that names how it is encrypted, with its value: a reference or a dictionary.
        if (preg_match('~/Encrypt\s*(?:\d+\s+\d+\s+R\b|<<)~', $bytes) !== 0) {
            throw new PaperRefused(PaperRefused::PASSWORD);
        }
    }

    /**
     * @return array{0: string, 1: string} the picture as kept, and its content type
     *
     * @throws PhotoRefused
     */
    private function picture(string $bytes, string $path): array
    {
        $type = PhotoType::of($bytes);

        if ($type === null || $type === PhotoType::Webp) {
            throw new PaperRefused(PaperRefused::NOT_A_PAPER);
        }

        $header = PhotoHeader::read($type, $bytes);

        if ($header->width > PhotoProcessor::MAX_SIDE || $header->height > PhotoProcessor::MAX_SIDE
            || $header->width * $header->height > PhotoProcessor::MAX_PIXELS) {
            throw new PaperRefused(PaperRefused::TOO_MANY_PIXELS);
        }

        $this->scan($path);

        if (! $header->whole) {
            throw new PaperRefused(PaperRefused::DAMAGED);
        }

        $picture = $this->processor->decode($type, $header, $path, fullSize: true);

        try {
            if ($this->processor->isBlank($picture)) {
                throw new PaperRefused(PaperRefused::BLANK);
            }

            return [$this->processor->fullSize($type, $picture), $type === PhotoType::Png ? CheckedPaper::PNG : CheckedPaper::JPEG];
        } finally {
            $picture->clear();
        }
    }

    private function scan(string $path): void
    {
        if ($this->scanner->scan($path) !== ScanVerdict::Clean) {
            throw new PaperRefused(PaperRefused::UNSAFE);
        }
    }
}
