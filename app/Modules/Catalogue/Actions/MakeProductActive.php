<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Locks\LockProductRange;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Queries\ProductGoLive;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Operations or an Admin makes a draft Product active (FR-12): Draft to
 * Active. "Before it can go live" is re-read under the locks (its range,
 * then the Product, whose lock covers its Supplier Costs), and a draft with
 * any line at Needs action is refused in words, naming the lines, whatever
 * the screen offered. No reason is needed. Audited.
 */
#[NeedsCapability(CatalogueCapabilities::PRODUCT_LIFECYCLE)]
final class MakeProductActive extends ProductLifecycleAction
{
    public const AUDIT_ACTION = 'catalogue.product_made_active';

    /**
     * @throws TransitionRefused when a line needs action, or the Product is not a draft
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId): ProductRecord
    {
        $rangeId = Str::isUuid($productId) ? Product::query()->whereKey(Str::lower($productId))->value('product_range_id') : null;

        return $this->runMove($actor, $productId, ProductStatus::ACTIVATE, self::AUDIT_ACTION, null, null, function (Product $product) use ($rangeId): void {
            // Read before the locks: a range moved meanwhile was not locked, so it is refused.
            if ($product->product_range_id !== $rangeId) {
                throw $this->refuse($product, 'status', ProductStatus::ACTIVATE, "{$product->sku} was moved to another range meanwhile. Reload it and try again. Nothing was changed.");
            }

            $lines = app(ProductGoLive::class)->for($product->id) ?? throw new ModelNotFoundException;

            if (ProductGoLive::needingAction($lines) !== []) {
                throw $this->refuse($product, 'status', ProductStatus::ACTIVATE, 'Nothing was changed: '.ProductGoLive::linesNeedAction($lines).'. Complete them first, then make it active.');
            }
        }, function () use ($rangeId): void {
            if (is_string($rangeId)) {
                app(LockProductRange::class)->handle($rangeId);
            }
        });
    }

    protected function notOffered(Product $product): string
    {
        return "{$product->sku} is {$product->status->label()}, so it cannot be made active. Only a draft is. Nothing was changed.";
    }
}
