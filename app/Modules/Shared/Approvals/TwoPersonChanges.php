<?php

namespace App\Modules\Shared\Approvals;

use LogicException;

/**
 * Every kind of change that needs a second person: a container singleton
 * each module declares its own into from its service provider, through
 * `callAfterResolving(TwoPersonChanges::class, ...)`. Each kind starts with
 * the declaring module's prefix.
 */
final class TwoPersonChanges
{
    /** @var array<string, class-string<TwoPersonChange>> */
    private array $kinds = [];

    /**
     * @param  class-string<TwoPersonChange>  $change
     */
    public function declare(string $kind, string $change): void
    {
        if (isset($this->kinds[$kind])) {
            throw new LogicException("The two-person change {$kind} is declared twice.");
        }

        $this->kinds[$kind] = $change;
    }

    public function of(string $kind): TwoPersonChange
    {
        return app($this->kinds[$kind] ?? throw new LogicException("No module declares the two-person change {$kind}."));
    }

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_keys($this->kinds);
    }
}
