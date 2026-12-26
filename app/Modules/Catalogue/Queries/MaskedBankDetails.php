<?php

namespace App\Modules\Catalogue\Queries;

/**
 * A Supplier's bank details as Admin and Finance see them on a page: masked
 * to the last four digits, and with nothing at all when the key does not open
 * them. The only form of them a page can hold (AD-27).
 */
final class MaskedBankDetails
{
    public function __construct(
        /** The record they are, for showing them in full. */
        public readonly string $id,
        public readonly bool $isReadable,
        public readonly string $bankName = '',
        public readonly string $accountName = '',
        /** "Naira (NGN)" */
        public readonly string $currency = '',
        public readonly string $lastFour = '',
        /** "Approved by Dayo Finance on Sat 26 Dec, 11:40 am. Asked for by Ada Founder."; null while they wait. */
        public readonly ?string $approved = null,
    ) {}
}
