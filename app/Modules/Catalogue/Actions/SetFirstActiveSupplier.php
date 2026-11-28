<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Locks\LockSupplier;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierCost;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Catalogue\StatusTables\SupplierStatus;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * An Admin sets a draft Product's first Active Supplier (FR-14): one that is
 * approved and has a Supplier Cost above zero for the Product. Any other
 * Supplier is refused in words, and so is a Product that already has one
 * (switching it is Story 2.16). The Supplier and then the Product are
 * locked, in the fixed root order, so neither changes while it is read.
 * Audited, naming the Supplier.
 */
#[NeedsCapability(CatalogueCapabilities::SET_ACTIVE_SUPPLIER)]
final class SetFirstActiveSupplier extends ProductAction
{
    public const AUDIT_ACTION = 'catalogue.active_supplier_set';

    /** Setting it is a change to a draft, checked against the table like any edit. */
    private const MOVE = ProductStatus::EDIT;

    /**
     * @throws InvalidProductDetails when the Supplier is missing, not approved, or has no cost for the Product
     * @throws TransitionRefused when the Product already has an Active Supplier, or is not a draft
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, string $supplierId): ProductRecord
    {
        if (! Str::isUuid($productId)) {
            throw new ModelNotFoundException;
        }

        $productId = Str::lower($productId);

        $this->transaction(function () use ($actor, $productId, $supplierId): void {
            $current = $this->lockActor($actor);
            $supplierId = Str::isUuid($supplierId) ? Str::lower($supplierId) : null;

            if ($supplierId === null || ! Supplier::query()->whereKey($supplierId)->exists()) {
                throw new InvalidProductDetails('supplier_id', 'Choose the Supplier to make the Active Supplier.');
            }

            // The Supplier, then the Product: the fixed order (AD-4).
            app(LockSupplier::class)->handle($supplierId);
            app(LockProduct::class)->handle($productId);
            $supplier = Supplier::query()->findOrFail($supplierId);
            $product = Product::query()->findOrFail($productId);

            if ($product->active_supplier_id !== null) {
                $holder = (string) Supplier::query()->whereKey($product->active_supplier_id)->value('legal_name');

                throw $this->refuse($product, 'status', self::MOVE, "{$product->sku} already has an Active Supplier: {$holder}. Switching it is a separate change. Nothing was changed.");
            }

            if ($product->status !== ProductStatus::Draft) {
                throw $this->refuse($product, 'status', self::MOVE, "{$product->sku} is {$product->status->label()}, so its first Active Supplier cannot be set here. Nothing was changed.");
            }

            $this->move($product, 'status', self::MOVE);

            if ($supplier->status !== SupplierStatus::Approved) {
                throw new InvalidProductDetails('supplier_id', "{$supplier->legal_name} is not approved, so it cannot be the Active Supplier. An Admin approves it on its Supplier page first.");
            }

            $cost = SupplierCost::query()->where('product_id', $product->id)->where('supplier_id', $supplier->id)->value('cost_usd');

            if ($cost === null || preg_match('/[1-9]/', (string) $cost) !== 1) {
                throw new InvalidProductDetails('supplier_id', "{$supplier->legal_name} has no Supplier Cost for {$product->sku}. Set one with \"Set a cost…\" first.");
            }

            $product->forceFill(['active_supplier_id' => $supplier->id]);
            $this->saveWithReason(Actor::staff((string) $current->getKey()), self::AUDIT_ACTION, $product, null, ['supplier' => $supplier->legal_name]);
        });

        return app(Products::class)->find($productId) ?? throw new ModelNotFoundException;
    }
}
