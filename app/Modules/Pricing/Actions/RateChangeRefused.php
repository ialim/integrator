<?php

namespace App\Modules\Pricing\Actions;

use RuntimeException;

/**
 * A Platform Rate change or reconfirmation a guard refused, in words, with
 * the size it was refused for when there is one. Nothing was saved.
 */
final class RateChangeRefused extends RuntimeException
{
    public function __construct(public readonly RateRefusal $why, string $message, public readonly ?RateCheck $check = null)
    {
        parent::__construct($message);
    }
}
