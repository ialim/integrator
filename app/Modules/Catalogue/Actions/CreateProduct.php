<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Locks\LockProductRange;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Operations or an Admin creates a Product (FR-12). It is saved as a Draft
 * and needs only a SKU no other Product has (whatever its case), a name and
 * an active Product Range; every other detail may be missing. The range is
 * locked first, so it cannot be retired while the Product joins it. No
 * reason is needed. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class CreateProduct extends ProductAction
{
    public const AUDIT_ACTION = 'catalogue.product_created';

    /**
     * @param  array<string, mixed>  $details  detail => value, as {@see ProductAction::DETAILS} names them
     *
     * @throws InvalidProductDetails with every refused detail
     * @throws AuthorizationException when $actor does not hold the capability
     */
    public function handle(Model $actor, array $details): ProductRecord
    {
        $typedSku = is_string($details['sku'] ?? null) ? $details['sku'] : '';

        $id = $this->guardingSku($typedSku, fn (): string => $this->transaction(function () use ($actor, $details): string {
            $current = $this->lockActor($actor);
            [$clean, $errors] = $this->details([...array_fill_keys(array_keys(self::NEEDED_TO_SAVE), null), ...$details]);
            $takenBy = null;
            $rangeId = $clean['product_range_id'] ?? null;

            if (is_string($rangeId) && ! isset($errors['product_range_id'])) {
                $refusal = self::rangeRefusal($this->lockRange($rangeId));

                if ($refusal !== null) {
                    $errors['product_range_id'] = $refusal;
                }
            }

            $sku = $clean['sku'] ?? null;
            $holder = is_string($sku) && ! isset($errors['sku']) ? self::holderOf($sku) : null;

            if ($holder !== null) {
                $errors['sku'] = InvalidProductDetails::skuTaken($holder->sku, $holder->name, $holder->id)->getMessage();
                $takenBy = $holder->id;
            }

            $product = new Product;
            $product->forceFill([...$clean, 'warranty_none' => (bool) ($clean['warranty_none'] ?? false), 'status' => ProductStatus::initial()]);
            self::refuseIfAny(self::checkWarranty($product, $errors), $takenBy);

            $this->saveAndAudit(Actor::staff((string) $current->getKey()), self::AUDIT_ACTION, $product);

            return $product->id;
        }));

        return app(Products::class)->find($id) ?? throw new LogicException("The Product {$id} was not saved.");
    }

    /** Locks the range and reads it under the lock; null when there is no such range. */
    private function lockRange(string $rangeId): ?ProductRange
    {
        if (! ProductRange::query()->whereKey($rangeId)->exists()) {
            return null;
        }

        app(LockProductRange::class)->handle($rangeId);

        return ProductRange::query()->find($rangeId);
    }
}
