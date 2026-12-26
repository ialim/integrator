<?php

namespace App\Modules\Catalogue\BankDetails;

use RuntimeException;

/**
 * Supplier bank details cannot be sealed or opened: the key is not set, or it
 * is not the one they were sealed under. Says nothing of the key or of the
 * details.
 */
final class BankDetailsUnreadable extends RuntimeException
{
    public const WORDS = 'the key that protects Suppliers\' bank details is missing or wrong here. Tell the founder.';

    public function __construct()
    {
        // No previous exception: its trace could hold what was being sealed.
        parent::__construct(ucfirst(self::WORDS));
    }
}
