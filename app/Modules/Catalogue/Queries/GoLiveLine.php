<?php

namespace App\Modules\Catalogue\Queries;

/**
 * One "Before it can go live" line as it stands for one Product: Clear or
 * Needs action, in words, and the details an edit may not clear from an
 * active Product while the line depends on them.
 */
final class GoLiveLine
{
    /**
     * @param  list<string>  $missing  the details whose absence holds the line back
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $clear,
        public readonly string $detail,
        public readonly array $missing,
        public readonly string $neededWords,
    ) {}

    /** "Clear · 24 months", "Needs action: missing end-of-life, software or licence". */
    public function words(): string
    {
        return $this->detail;
    }
}
