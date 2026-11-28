<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Queries\ProductRecord;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\StatusTables\TransitionRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Operations or an Admin quarantines an active Product (FR-12), with a
 * written reason: a flag, not a state, so it stays Active but is not on
 * sale while the flag is on. The reason is shown on the Product and kept in
 * the audit row. A draft or a discontinued Product is not quarantined.
 */
#[NeedsCapability(CatalogueCapabilities::PRODUCT_LIFECYCLE)]
final class QuarantineProduct extends ProductLifecycleAction
{
    public const AUDIT_ACTION = 'catalogue.product_quarantined';

    public const REASON_NEEDED = 'Give a reason for quarantining it. It is shown on the Product while it is quarantined, and kept in History.';

    /**
     * @throws InvalidProductDetails when the reason is missing
     * @throws TransitionRefused when the Product is not active, or is already quarantined
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, string $reason): ProductRecord
    {
        return $this->runMove($actor, $productId, ProductStatus::QUARANTINE, self::AUDIT_ACTION, $reason, self::REASON_NEEDED, function (Product $product, ?string $reason): void {
            if ($product->quarantined) {
                throw $this->refuse($product, 'status', ProductStatus::QUARANTINE, "{$product->sku} is already quarantined. Nothing was changed.");
            }

            $product->forceFill(['quarantined' => true, 'quarantine_reason' => $reason]);
        });
    }

    /** The reason is kept once, under 'reason', not again as the quarantine_reason difference. */
    protected function unaudited(): array
    {
        return ['quarantine_reason'];
    }

    protected function notOffered(Product $product): string
    {
        return "{$product->sku} is {$product->status->label()}, so it cannot be quarantined. Only an active Product is. Nothing was changed.";
    }
}
