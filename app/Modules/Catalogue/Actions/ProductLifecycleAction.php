<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Locks\LockProduct;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Audit\Actor;
use App\Modules\Shared\StatusTables\TransitionRefused;
use App\Modules\Shared\StatusTables\Transitions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * What a Product's lifecycle moves share (FR-12): the actor and then the
 * Product locked in the fixed order, the move checked against
 * {@see ProductStatus::moves()} as the Product stands under the lock, a
 * move the table does not allow from its state refused in words, and the
 * change saved and audited with its reason.
 */
abstract class ProductLifecycleAction extends ProductAction
{
    /**
     * Runs a lifecycle move on one Product: $before runs under the locks,
     * after the table allowed the move and before it is made, and may refuse
     * or change the Product; then the move is made and audited.
     *
     * @param  ?string  $reasonRefusal  when the move needs a reason: the words refusing a missing one
     * @param  Closure(Product, ?string): void  $before  given the Product and the reason as kept
     * @param  ?Closure(): void  $lockFirst  locks any root that ranks before the Product
     *
     * @throws InvalidProductDetails when a needed reason is missing
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws TransitionRefused when the move is not allowed from the Product's state
     * @throws ModelNotFoundException when the Product does not exist
     */
    protected function runMove(Model $actor, string $productId, string $move, string $auditAction, ?string $reason, ?string $reasonRefusal, Closure $before, ?Closure $lockFirst = null): ProductRecord
    {
        if (! Str::isUuid($productId)) {
            throw new ModelNotFoundException;
        }

        $productId = Str::lower($productId);

        $this->transaction(function () use ($actor, $productId, $move, $auditAction, $reason, $reasonRefusal, $before, $lockFirst): void {
            $current = $this->lockActor($actor);

            if ($lockFirst !== null) {
                $lockFirst();
            }

            app(LockProduct::class)->handle($productId);
            $product = Product::query()->findOrFail($productId);

            if (Transitions::target($product->status, $move) === null) {
                throw $this->refuse($product, 'status', $move, $this->notOffered($product));
            }

            $kept = $reasonRefusal === null ? null : self::reasonFor($reason, $reasonRefusal);
            $before($product, $kept);
            $this->move($product, 'status', $move);
            $this->saveWithReason(Actor::staff((string) $current->getKey()), $auditAction, $product, $kept, [], $this->unaudited());
        });

        return app(Products::class)->find($productId) ?? throw new ModelNotFoundException;
    }

    /**
     * Fields the audit row leaves out for this move: the reason key already says them.
     *
     * @return list<string>
     */
    protected function unaudited(): array
    {
        return [];
    }

    /** Why the move is not offered from the Product's state, in words. */
    abstract protected function notOffered(Product $product): string;
}
