<?php

namespace App\Modules\Catalogue\Fakes;

use App\Modules\Catalogue\Contracts\FileScanner;
use App\Modules\Catalogue\Contracts\ScanVerdict;
use App\Modules\Shared\Providers\ScriptsOutcomes;

/**
 * The malware scanner for testing, staging and a local run with no provider
 * (AD-15, TC-3): reads nothing, and finds every file clean unless a test
 * says otherwise. A test scripts failures with {@see ScriptsOutcomes::script()}
 * and a finding with {@see self::findInNext()}.
 */
final class FakeFileScanner implements FileScanner
{
    use ScriptsOutcomes;

    private int $infected = 0;

    /** The next $files scanned without a failure are infected. */
    public function findInNext(int $files = 1): static
    {
        $this->infected += $files;

        return $this;
    }

    public function scan(string $path): ScanVerdict
    {
        $this->play('scan');

        if ($this->infected === 0) {
            return ScanVerdict::Clean;
        }

        $this->infected--;

        return ScanVerdict::Infected;
    }
}
