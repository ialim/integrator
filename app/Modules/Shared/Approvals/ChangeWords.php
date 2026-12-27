<?php

namespace App\Modules\Shared\Approvals;

use Closure;

/**
 * A change that needs a second person, in words for the Approvals page.
 */
final class ChangeWords
{
    /**
     * @param  string  $name  short, for the list: "Platform Rate +3.4%"
     * @param  string  $title  "Platform Rate: ₦1,368.00 to ₦1,414.50"
     * @param  string  $rule  short, for the list: "Above 3% needs two"
     * @param  string  $why  why two people are needed, in sentences
     * @param  list<string>  $effects  what approving it does, a sentence each
     * @param  array<string, string>  $facts  label => value: "Source" => "Our bank"
     * @param  array{url: string, label: string}|null  $link  the record the change is about, for a person who needs to open it first
     * @param  (Closure(): BeforeAndAfter)|null  $beforeAndAfter  what it would do to a few real things, worked out only when asked, while the change waits
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $rule,
        public readonly string $why,
        public readonly array $effects,
        public readonly array $facts,
        public readonly ?array $link = null,
        public readonly ?Closure $beforeAndAfter = null,
    ) {}
}
