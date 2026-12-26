<?php

namespace App\Modules\Catalogue\Queries;

/**
 * Whether a Supplier has bank details in force, and whether a change of them
 * waits for Finance. All that Operations is ever sent about them.
 */
final class BankDetailsStanding
{
    public function __construct(public readonly bool $inForce, public readonly bool $isWaiting) {}

    public function words(): string
    {
        return match (true) {
            $this->isWaiting => 'Bank details waiting for Finance',
            $this->inForce => 'Bank details on file',
            default => 'No bank details on file',
        };
    }
}
