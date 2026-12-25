<?php

namespace App\Modules\Catalogue\Providers;

use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Contracts\ScanVerdict;
use App\Modules\Shared\Providers\ProviderErrored;

/**
 * The production scanner until a provider is chosen (deferred-work.md): it
 * fails closed. Every scan fails, so every photo stays unchecked and none is
 * promoted.
 */
final class NoFileScanner implements FileScanner
{
    public function scan(string $path): ScanVerdict
    {
        throw new ProviderErrored('No file scanner is set up, so no file can be scanned.');
    }
}
