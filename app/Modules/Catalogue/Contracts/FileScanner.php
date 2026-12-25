<?php

namespace App\Modules\Catalogue\Contracts;

use App\Modules\Catalogue\Fakes\FakeFileScanner;
use App\Modules\Catalogue\Providers\NoFileScanner;
use App\Modules\Shared\Providers\HasFake;
use App\Modules\Shared\Providers\ProviderFailure;

/**
 * Scans one file for malware (AD-15). Until a provider is chosen, production
 * binds {@see NoFileScanner}, which fails every scan, so nothing is
 * promoted; testing and staging bind {@see FakeFileScanner}.
 */
#[HasFake(FakeFileScanner::class)]
interface FileScanner
{
    /**
     * @param  string  $path  a local copy of the file
     *
     * @throws ProviderFailure when there is no verdict: never read it as clean
     */
    public function scan(string $path): ScanVerdict;
}
