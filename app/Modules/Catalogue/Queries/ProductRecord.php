<?php

namespace App\Modules\Catalogue\Queries;

use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Pricing\Queries\ProductPrice;

/**
 * One Product as the console reads it: every detail (null when not given,
 * a yes-or-no answer as true, false or null), its state and quarantine, its
 * range and whether that range needs a compliance reference, the Platform
 * Markup it takes from its range and its Active Supplier (both Admin's),
 * its Supplier Costs, and its "Before it can go live" lines. Staff-only:
 * never on an Integrator surface or API.
 */
final class ProductRecord
{
    /**
     * @param  array<string, mixed>  $details  detail => value, every detail staff record
     * @param  list<SupplierCostRow>  $costs  by Supplier name
     * @param  list<GoLiveLine>  $goLive  "Before it can go live", in order
     * @param  ProductPrice|null  $price  as Pricing worked it out when this was read
     */
    public function __construct(
        public readonly string $id,
        public readonly string $sku,
        public readonly string $name,
        public readonly array $details,
        public readonly string $status,
        public readonly string $statusLabel,
        public readonly string $rangeId,
        public readonly string $rangeName,
        public readonly bool $complianceNeeded,
        public readonly string $complianceLabel,
        public readonly ?string $markupWords,
        public readonly ?string $activeSupplierName,
        public readonly array $costs,
        public readonly ?string $activeSupplierId = null,
        public readonly bool $quarantined = false,
        public readonly ?string $quarantineReason = null,
        public readonly array $goLive = [],
        public readonly ?ProductPrice $price = null,
    ) {}

    public function state(): ProductStatus
    {
        return ProductStatus::from($this->status);
    }

    public function isDraft(): bool
    {
        return $this->state() === ProductStatus::Draft;
    }

    public function isActive(): bool
    {
        return $this->state() === ProductStatus::Active;
    }

    public function isDiscontinued(): bool
    {
        return $this->state() === ProductStatus::Discontinued;
    }

    /** "On sale" is no more than this until the Integrator surface arrives: active and not quarantined. */
    public function isOnSale(): bool
    {
        return $this->isActive() && ! $this->quarantined;
    }

    /** "On sale", "Quarantined, not on sale", "Not on sale". */
    public function saleWords(): string
    {
        return match (true) {
            $this->isOnSale() => 'On sale',
            $this->quarantined => 'Quarantined, not on sale',
            default => 'Not on sale',
        };
    }

    /** "Active · On sale", "Active · Quarantined, not on sale", "Draft · Not on sale". */
    public function lifecycleWords(): string
    {
        return "{$this->statusLabel} · {$this->saleWords()}";
    }

    /**
     * The lines that need action.
     *
     * @return list<GoLiveLine>
     */
    public function needingAction(): array
    {
        return ProductGoLive::needingAction($this->goLive);
    }

    /** Every "Before it can go live" line is Clear. */
    public function isReadyToGoLive(): bool
    {
        return $this->needingAction() === [];
    }

    /** "4 of 6 clear". */
    public function progressWords(): string
    {
        $total = count($this->goLive);

        return ($total - count($this->needingAction()))." of {$total} clear";
    }

    /** "Off because 2 lines need action: a Warranty Period or None and an Active Supplier …." */
    public function offBecause(): string
    {
        return 'Off because '.ProductGoLive::linesNeedAction($this->goLive).'.';
    }

    /** Whether an Admin may still choose the first Active Supplier here (Story 2.16 switches one). */
    public function needsFirstActiveSupplier(): bool
    {
        return $this->isDraft() && $this->activeSupplierId === null;
    }

    /** A detail as given, or null when it is missing. */
    public function detail(string $field): mixed
    {
        return $this->details[$field] ?? null;
    }

    /** "CAM-0415 · 8MP PoE bullet camera". */
    public function heading(): string
    {
        return "{$this->sku} · {$this->name}";
    }

    /** "25%, from IP cameras", or "Not set" when the range has no markup. */
    public function markupFrom(): string
    {
        return $this->markupWords === null ? 'Not set' : "{$this->markupWords}, from {$this->rangeName}";
    }

    /** "None yet" until an Admin chooses one. */
    public function activeSupplierWords(): string
    {
        return $this->activeSupplierName ?? 'None yet';
    }

    public function costFrom(string $supplierId): ?SupplierCostRow
    {
        foreach ($this->costs as $cost) {
            if ($cost->supplierId === $supplierId) {
                return $cost;
            }
        }

        return null;
    }

    /**
     * The Product's own audit subject and each of its Supplier Costs', for its History.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function auditSubjects(): array
    {
        return [
            [Products::AUDIT_SUBJECT, $this->id],
            ...array_map(fn (SupplierCostRow $cost): array => [Products::COST_AUDIT_SUBJECT, $cost->id], $this->costs),
        ];
    }
}
