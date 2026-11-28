<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Locks\LockProductRange;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Operations or an Admin edits a draft Product's details. Only the details
 * given change, and a draft needs no reason (Story 2.4 adds reasons for live
 * Products). The SKU never changes: a different one is refused, here and by
 * a database trigger. A Product moved to another range locks both ranges
 * before the Product, and a retired range takes no Product. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class EditProduct extends ProductAction
{
    public const AUDIT_ACTION = 'catalogue.product_edited';

    /**
     * @param  array<string, mixed>  $details  detail => value, only the details to change
     *
     * @throws InvalidProductDetails with every refused detail, or when nothing would change
     * @throws TransitionRefused when the Product takes no edits in its state, or moved range meanwhile
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, array $details): ProductRecord
    {
        if (! Str::isUuid($productId)) {
            throw new ModelNotFoundException;
        }

        $productId = Str::lower($productId);

        $this->transaction(function () use ($actor, $productId, $details): void {
            $current = $this->lockActor($actor);
            $before = Product::query()->findOrFail($productId);
            [$clean, $errors] = $this->details($details);

            if (array_key_exists('sku', $details)) {
                if (($clean['sku'] ?? null) !== $before->sku) {
                    $errors['sku'] = InvalidProductDetails::skuUnchangeable()->getMessage();
                }

                unset($clean['sku']);
            }

            $newRange = $clean['product_range_id'] ?? null;
            $moves = is_string($newRange) && ! isset($errors['product_range_id']) && $newRange !== $before->product_range_id;

            if ($moves && ! ProductRange::query()->whereKey($newRange)->exists()) {
                $errors['product_range_id'] = self::NEEDED_TO_SAVE['product_range_id'];
                $moves = false;
            }

            // Both ranges, then the Product: the fixed order (AD-4).
            if ($moves) {
                app(LockProductRange::class)->handle($before->product_range_id, (string) $newRange);
            }

            app(LockProduct::class)->handle($productId);
            $product = Product::query()->findOrFail($productId);

            // Read before the locks: a move made meanwhile is refused, so no range changes unlocked.
            if ($product->product_range_id !== $before->product_range_id) {
                throw $this->refuse($product, 'status', 'edit', "{$product->sku} was moved to another range while you were editing. Reload it and try again. Nothing was saved.");
            }

            $this->move($product, 'status', 'edit');

            if ($moves) {
                $refusal = self::rangeRefusal(ProductRange::query()->find($newRange));

                if ($refusal !== null) {
                    $errors['product_range_id'] = $refusal;
                }
            }

            if (isset($errors['product_range_id'])) {
                unset($clean['product_range_id']);
            }

            $product->forceFill($clean);
            self::refuseIfAny(self::checkWarranty($product, $errors));

            if (! $product->isDirty()) {
                throw InvalidProductDetails::nothingChanged();
            }

            $this->saveAndAudit(Actor::staff((string) $current->getKey()), self::AUDIT_ACTION, $product);
        });

        return app(Products::class)->find($productId) ?? throw new ModelNotFoundException;
    }
}
