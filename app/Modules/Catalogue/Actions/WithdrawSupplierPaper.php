<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\StatusTables\SupplierPaperStatus;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Operations or an Admin withdraws a paper's current version, with a
 * required reason. It stays listed and can still be opened; no older version
 * comes back, so the paper has none until a new one is uploaded. The
 * Supplier's approval does not change. Audited with the reason.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_SUPPLIERS)]
final class WithdrawSupplierPaper extends SupplierPaperAction
{
    public const AUDIT_ACTION = 'catalogue.supplier_paper_withdrawn';

    public const NOT_CURRENT = 'Only the current version of a paper can be withdrawn. Nothing was changed.';

    public function __construct(private readonly Clock $clock) {}

    /**
     * @throws InvalidSupplierDetails when the reason is missing
     * @throws TransitionRefused when it is not the current version
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Supplier or the paper does not exist
     */
    public function handle(Model $actor, string $supplierId, string $paperId, string $reason): void
    {
        $this->transaction(function () use ($actor, $supplierId, $paperId, $reason): void {
            $supplier = $this->lockSupplier($actor, $supplierId);
            $paper = self::paper($supplier, $paperId);

            if ($paper->status !== SupplierPaperStatus::Current) {
                throw $this->refuse($paper, 'status', SupplierPaperStatus::WITHDRAW, self::NOT_CURRENT);
            }

            $reason = $this->reason($reason);
            $this->move($paper, 'status', SupplierPaperStatus::WITHDRAW);
            $paper->forceFill(['withdrawn_by' => (string) $actor->getKey(), 'withdrawn_at' => $this->clock->now(), 'withdrawn_reason' => $reason])->save();
            $this->auditPaper(Actor::staff((string) $actor->getKey()), self::AUDIT_ACTION, $supplier, $paper, ['version' => $paper->version, 'reason' => $reason]);
        });
    }
}
