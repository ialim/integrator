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
 * Operations or an Admin discontinues an active Product (FR-12), with a
 * written reason: Active to Discontinued, which is final. No move leaves
 * it; a replacement is a new Product with a new SKU. A quarantined Product
 * leaves quarantine as it is discontinued. Audited with the reason.
 */
#[NeedsCapability(CatalogueCapabilities::PRODUCT_LIFECYCLE)]
final class DiscontinueProduct extends ProductLifecycleAction
{
    public const AUDIT_ACTION = 'catalogue.product_discontinued';

    public const REASON_NEEDED = 'Give a reason for discontinuing it. It is kept on record with the change and shown in History.';

    /**
     * @throws InvalidProductDetails when the reason is missing
     * @throws TransitionRefused when the Product is not active
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, string $reason): ProductRecord
    {
        return $this->runMove($actor, $productId, ProductStatus::DISCONTINUE, self::AUDIT_ACTION, $reason, self::REASON_NEEDED, function (Product $product): void {
            $product->forceFill(['quarantined' => false, 'quarantine_reason' => null]);
        });
    }

    protected function notOffered(Product $product): string
    {
        return "{$product->sku} is {$product->status->label()}, so it cannot be discontinued. Only an active Product is. Nothing was changed.";
    }
}
