<?php

namespace App\Modules\Catalogue\BankDetails;

/**
 * Why somebody shows a Supplier's full bank details: the reason code the
 * audit trail keeps, in the order the dialog lists them.
 */
enum ShowReason: string
{
    case Paying = 'paying';
    case Checking = 'checking';
    case Dispute = 'dispute';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Paying => 'Paying the Supplier',
            self::Checking => 'Checking with the Supplier or bank',
            self::Dispute => 'Dispute',
            self::Other => 'Other, with a note',
        };
    }

    /**
     * @return array<string, string> code => words
     */
    public static function options(): array
    {
        return array_column(array_map(fn (self $reason): array => [$reason->value, $reason->label()], self::cases()), 1, 0);
    }
}
