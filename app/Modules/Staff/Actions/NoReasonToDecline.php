<?php

namespace App\Modules\Staff\Actions;

use InvalidArgumentException;

/** A change was declined without a reason, which whoever asked for it needs. Nothing was saved. */
final class NoReasonToDecline extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Give a reason for declining. The person who asked reads it.');
    }
}
