<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Locks\LockProductRange;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductRange;
use App\Modules\Catalogue\Models\Supplier;
use App\Modules\Catalogue\Models\SupplierCost;
use App\Modules\Catalogue\Queries\GoLiveLine;
use App\Modules\Catalogue\Queries\ProductGoLive;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Operations or an Admin edits a draft or an active Product's details. Only
 * the details given change. A draft needs no reason; an active Product
 * needs one, kept in the audit row, and an edit that would clear a detail a
 * "Before it can go live" line depends on is refused, naming the line. A
 * discontinued Product takes no edits. The SKU never changes: a different
 * one is refused, here and by a database trigger. A Product moved to
 * another range locks both ranges before the Product, and a retired range
 * takes no Product. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::RECORD_PRODUCTS)]
final class EditProduct extends ProductAction
{
    public const AUDIT_ACTION = 'catalogue.product_edited';

    public const REASON_NEEDED = 'Give a reason for changing an active Product. It is kept on record with the change and shown in History.';

    /**
     * @param  array<string, mixed>  $details  detail => value, only the details to change
     * @param  ?string  $reason  needed when the Product is active
     *
     * @throws InvalidProductDetails with every refused detail, or when nothing would change
     * @throws TransitionRefused when the Product takes no edits in its state, or moved range meanwhile
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, array $details, ?string $reason = null): ProductRecord
    {
        if (! Str::isUuid($productId)) {
            throw new ModelNotFoundException;
        }

        $productId = Str::lower($productId);

        $this->transaction(function () use ($actor, $productId, $details, $reason): void {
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
                throw $this->refuse($product, 'status', ProductStatus::EDIT, "{$product->sku} was moved to another range while you were editing. Reload it and try again. Nothing was saved.");
            }

            $this->move($product, 'status', $this->editMoveFor($product));

            if ($moves) {
                $refusal = self::rangeRefusal(ProductRange::query()->find($newRange));

                if ($refusal !== null) {
                    $errors['product_range_id'] = $refusal;
                }
            }

            if (isset($errors['product_range_id'])) {
                unset($clean['product_range_id']);
            }

            $live = $product->status === ProductStatus::Active;
            $clearBefore = $live ? self::clearLineKeys($product) : [];
            $product->forceFill($clean);
            $errors = self::checkWarranty($product, $errors);

            if ($live) {
                $errors = self::keepLiveLines($product, $errors, $clearBefore);
            }

            $reason = SupplierAction::trimmed((string) $reason);

            if ($live && $reason === '' && $product->isDirty()) {
                $errors['reason'] = self::REASON_NEEDED;
            }

            self::refuseIfAny($errors);

            if (! $product->isDirty()) {
                throw InvalidProductDetails::nothingChanged();
            }

            $this->saveWithReason(Actor::staff((string) $current->getKey()), self::AUDIT_ACTION, $product, $reason === '' ? null : $reason);
        });

        return app(Products::class)->find($productId) ?? throw new ModelNotFoundException;
    }

    /**
     * Adds a refusal for each detail an active Product would lose that a
     * "Before it can go live" line depends on, in the line's words: "An
     * active Product needs its Warranty Period." Only a line that was clear
     * before this edit is held: one already needing action (say, the range
     * came to need a compliance reference after go-live) blocks no
     * unrelated edit. Read under the locks.
     *
     * @param  array<string, string>  $errors
     * @param  list<string>  $clearBefore  the keys of the lines clear before the edit
     * @return array<string, string>
     */
    private static function keepLiveLines(Product $product, array $errors, array $clearBefore): array
    {
        foreach (ProductGoLive::needingAction(self::lines($product)) as $line) {
            if (! in_array($line->key, $clearBefore, true)) {
                continue;
            }

            foreach ($line->missing as $field) {
                $errors[$field] ??= $line->neededWords;
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private static function clearLineKeys(Product $product): array
    {
        $keys = [];

        foreach (self::lines($product) as $line) {
            if ($line->clear) {
                $keys[] = $line->key;
            }
        }

        return $keys;
    }

    /**
     * @return list<GoLiveLine>
     */
    private static function lines(Product $product): array
    {
        $range = ProductRange::query()->find($product->product_range_id);
        $supplier = $product->active_supplier_id === null ? null : Supplier::query()->whereKey($product->active_supplier_id)->value('legal_name');
        $cost = $product->active_supplier_id === null ? null : SupplierCost::query()
            ->where('product_id', $product->id)
            ->where('supplier_id', $product->active_supplier_id)
            ->value('cost_usd');

        return ProductGoLive::evaluate($product, $range, $supplier === null ? null : (string) $supplier, $cost === null ? null : (string) $cost);
    }
}
