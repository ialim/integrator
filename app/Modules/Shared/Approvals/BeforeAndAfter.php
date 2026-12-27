<?php

namespace App\Modules\Shared\Approvals;

/**
 * What a waiting change would do to a few real things, side by side, in
 * words: drawn by <x-shared::before-and-after> while the change waits.
 */
final class BeforeAndAfter
{
    /**
     * @param  string  $heading  "What Products would cost"
     * @param  string  $caption  what the figures are, with their unit in words
     * @param  string  $item  the first column's heading: "Product"
     * @param  list<array{name: string, now: string, after: string}>  $rows
     * @param  string  $note  which things these are, or why there are none
     */
    public function __construct(
        public readonly string $heading,
        public readonly string $caption,
        public readonly string $item,
        public readonly array $rows,
        public readonly string $note,
    ) {}
}
