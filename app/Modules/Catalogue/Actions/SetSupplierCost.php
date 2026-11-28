<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierCost;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Audit\AuditChanges;
use App\Modules\Shared\Audit\PersonalFields;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Formats\Format;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Operations or an Admin sets a Product's Supplier Cost from one recorded
 * Supplier (FR-12, FR-14): USD, above zero (here and by a database CHECK),
 * stored to four decimal places with the date it was set, from the Clock in
 * West Africa Time. The first cost from a Supplier needs no reason; every
 * later change needs one, kept in the audit row and shown in History. The
 * latest cost per Supplier is the current one. A discontinued Product takes
 * no cost. It never makes the Supplier the Active Supplier: that is
 * Admin's ({@see SetFirstActiveSupplier}, and Story 2.16).
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class SetSupplierCost extends ProductAction
{
    public const AUDIT_SET = 'catalogue.supplier_cost_set';

    public const AUDIT_CHANGED = 'catalogue.supplier_cost_changed';

    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  string  $cost  as typed: "55", "55.00", "USD 55.00"
     * @param  ?string  $reason  needed when the Supplier already has a cost for this Product
     *
     * @throws InvalidProductDetails when the Supplier, the cost or the reason is refused
     * @throws TransitionRefused when the Product takes no changes in its state
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, string $supplierId, string $cost, ?string $reason = null): ProductRecord
    {
        if (! Str::isUuid($productId)) {
            throw new ModelNotFoundException;
        }

        $productId = Str::lower($productId);

        $this->transaction(function () use ($actor, $productId, $supplierId, $cost, $reason): void {
            $current = $this->lockActor($actor);
            app(LockProduct::class)->handle($productId);
            $product = Product::query()->findOrFail($productId);
            $this->move($product, 'status', $this->editMoveFor($product));

            $supplier = Str::isUuid($supplierId) ? Supplier::query()->find(Str::lower($supplierId)) : null;

            if (! $supplier instanceof Supplier) {
                throw new InvalidProductDetails('supplier_id', 'Choose the Supplier this cost is from.');
            }

            $amount = UsdAmount::parse($cost);
            $row = SupplierCost::query()->where('product_id', $product->id)->where('supplier_id', $supplier->id)->first();
            $reason = SupplierAction::trimmed((string) $reason);

            if ($row !== null && $row->cost_usd === $amount) {
                throw new InvalidProductDetails('cost_usd', "The cost from {$supplier->legal_name} is already ".UsdAmount::words($amount).'. Enter a different cost, or cancel.');
            }

            if ($row !== null && $reason === '') {
                throw new InvalidProductDetails('reason', 'Give a reason for changing the cost. It is kept on record with the change and shown in History.');
            }

            $row ??= (new SupplierCost)->forceFill(['product_id' => $product->id, 'supplier_id' => $supplier->id]);
            $action = $row->exists ? self::AUDIT_CHANGED : self::AUDIT_SET;
            $row->forceFill([
                'cost_usd' => $amount,
                'set_on' => $this->clock->now()->setTimezone(Format::TIMEZONE)->format('Y-m-d'),
            ]);

            $changes = AuditChanges::pending($row, app(PersonalFields::class));
            $row->save();
            $this->audit(Actor::staff((string) $current->getKey()), $action, $row, [
                ...$changes,
                'product' => $product->sku,
                'supplier' => $supplier->legal_name,
                ...($reason === '' ? [] : ['reason' => $reason]),
            ]);
        });

        return app(Products::class)->find($productId) ?? throw new ModelNotFoundException;
    }
}
