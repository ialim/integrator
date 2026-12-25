<?php

namespace App\Modules\Shared\Uploads;

/**
 * Which module owns each purpose a file is uploaded for. A container
 * singleton: modules declare theirs from their service provider.
 */
final class UploadPurposes
{
    /** @var array<string, class-string<UploadOwner>> */
    private array $owners = [];

    /**
     * @param  class-string<UploadOwner>  $owner
     */
    public function declare(string $purpose, string $owner): void
    {
        $this->owners[$purpose] = $owner;
    }

    public function ownerOf(string $purpose): ?UploadOwner
    {
        return isset($this->owners[$purpose]) ? app($this->owners[$purpose]) : null;
    }
}
