<?php

namespace App\Modules\Catalogue\Events;

use App\Modules\Shared\Events\OutboxEvent;
use App\Modules\Shared\Support\Iso8601;
use Carbon\CarbonImmutable;

/**
 * A Finance member agreed to a Supplier's bank details, and they are in
 * force. Identifiers and facts only, never a detail (AD-27). Epic 11 emails
 * Admin and Finance from it.
 */
final class SupplierBankDetailsApproved implements OutboxEvent
{
    public function __construct(
        public readonly string $supplierId,
        public readonly string $approvalId,
        public readonly string $askedBy,
        public readonly string $approvedBy,
        public readonly CarbonImmutable $approvedAt,
        /** Whether they took the place of others. */
        public readonly bool $replaced,
    ) {}

    public static function type(): string
    {
        return 'catalogue.supplier_bank_details_approved';
    }

    public function aggregateType(): string
    {
        return 'supplier';
    }

    public function aggregateId(): string
    {
        return $this->supplierId;
    }

    public function payload(): array
    {
        return [
            'supplier_id' => $this->supplierId,
            'approval_id' => $this->approvalId,
            'asked_by' => $this->askedBy,
            'approved_by' => $this->approvedBy,
            'approved_at' => Iso8601::format($this->approvedAt),
            'replaced' => $this->replaced,
        ];
    }
}
