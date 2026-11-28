<?php

namespace App\Modules\Catalogue\Queries;

/**
 * One Product as the console reads it: every detail (null when not given,
 * a yes-or-no answer as true, false or null), its state, its range and
 * whether that range needs a compliance reference, the Platform Markup it
 * takes from its range and its Active Supplier (both read-only here), and
 * its Supplier Costs. Staff-only: never on an Integrator surface or API.
 */
final class ProductRecord
{
    /**
     * @param  array<string, mixed>  $details  detail => value, every detail staff record
     * @param  list<SupplierCostRow>  $costs  by Supplier name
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
    ) {}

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

    /** "None yet" until an Admin chooses one (Stories 2.4 and 2.16). */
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
