<?php

namespace App\Modules\Catalogue\Images;

use App\Modules\Catalogue\Actions\ProductImageAction;
use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Contracts\ScanVerdict;
use App\Modules\Shared\Providers\ProviderErrored;
use App\Modules\Shared\Providers\ProviderFailure;
use App\Modules\Shared\Uploads\UploadStorage;

/**
 * A quarantined photo's checks, in order: its size in storage; what its
 * bytes say it is; its width and height, before anything is decoded; the
 * scan; the whole of it decoded; and not blank. Then its derivatives are
 * stored under media/, each named by its own hash. Runs outside any
 * transaction, and changes no record.
 */
final class PhotoChecker
{
    public const MEDIA = 'media/';

    public function __construct(
        private readonly UploadStorage $storage,
        private readonly FileScanner $scanner,
        private readonly PhotoProcessor $processor,
    ) {}

    /** Where a derivative is kept. */
    public static function mediaKey(string $sha256): string
    {
        return self::MEDIA.$sha256.'.webp';
    }

    /**
     * @return array<int, string> width => the SHA-256 of the derivative stored for it
     *
     * @throws PhotoRefused with the sentence its row keeps
     * @throws ProviderFailure when storage or the scanner gives no answer
     */
    public function check(string $storageKey): array
    {
        $size = $this->storage->size($storageKey) ?? throw new ProviderErrored('The quarantined file is not in storage.');

        if ($size > ProductImageAction::MAX_BYTES) {
            throw new PhotoRefused(PhotoRefused::TOO_BIG);
        }

        if ($size === 0) {
            throw new PhotoRefused(PhotoRefused::BLANK);
        }

        $path = tempnam(sys_get_temp_dir(), 'photo');

        if ($path === false) {
            throw new ProviderErrored('There is nowhere to put the file while it is checked.');
        }

        try {
            $this->storage->download($storageKey, $path);

            return $this->checkFile($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return array<int, string>
     */
    private function checkFile(string $path): array
    {
        $bytes = (string) file_get_contents($path);
        $type = PhotoType::of($bytes) ?? throw new PhotoRefused(PhotoRefused::NOT_A_PHOTO);
        $header = PhotoHeader::read($type, $bytes);
        unset($bytes);

        if ($header->width > PhotoProcessor::MAX_SIDE || $header->height > PhotoProcessor::MAX_SIDE
            || $header->width * $header->height > PhotoProcessor::MAX_PIXELS) {
            throw new PhotoRefused(PhotoRefused::TOO_MANY_PIXELS);
        }

        if ($this->scanner->scan($path) !== ScanVerdict::Clean) {
            throw new PhotoRefused(PhotoRefused::UNSAFE);
        }

        if (! $header->whole) {
            throw new PhotoRefused(PhotoRefused::DAMAGED);
        }

        $photo = $this->processor->decode($type, $header, $path);

        try {
            if ($this->processor->isBlank($photo)) {
                throw new PhotoRefused(PhotoRefused::BLANK);
            }

            $hashes = [];

            foreach ($this->processor->derivatives($type, $photo) as $width => $webp) {
                $hashes[$width] = hash('sha256', $webp);
                $this->storage->putOnce(self::mediaKey($hashes[$width]), $webp, 'image/webp');
            }

            return $hashes;
        } finally {
            $photo->clear();
        }
    }
}
