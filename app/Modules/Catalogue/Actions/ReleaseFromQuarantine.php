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
 * Operations or an Admin clears an active Product's quarantine flag (FR-12),
 * with a written reason kept in the audit row. A Product that is not
 * quarantined is refused in words.
 */
#[NeedsCapability(CatalogueCapabilities::PRODUCT_LIFECYCLE)]
final class ReleaseFromQuarantine extends ProductLifecycleAction
{
    public const AUDIT_ACTION = 'catalogue.product_released_from_quarantine';

    public const REASON_NEEDED = 'Give a reason for releasing it from quarantine. It is kept on record with the change and shown in History.';

    /**
     * @throws InvalidProductDetails when the reason is missing
     * @throws TransitionRefused when the Product is not active, or is not quarantined
     * @throws AuthorizationException when $actor does not hold the capability
     * @throws ModelNotFoundException when the Product does not exist
     */
    public function handle(Model $actor, string $productId, string $reason): ProductRecord
    {
        return $this->runMove($actor, $productId, ProductStatus::RELEASE, self::AUDIT_ACTION, $reason, self::REASON_NEEDED, function (Product $product): void {
            if (! $product->quarantined) {
                throw $this->refuse($product, 'status', ProductStatus::RELEASE, "{$product->sku} is not quarantined. Nothing was changed.");
            }

            $product->forceFill(['quarantined' => false, 'quarantine_reason' => null]);
        });
    }

    /** The reason is kept once, under 'reason', not again as the quarantine_reason difference. */
    protected function unaudited(): array
    {
        return ['quarantine_reason'];
    }

    protected function notOffered(Product $product): string
    {
        return "{$product->sku} is {$product->status->label()}, so it has no quarantine to clear. Nothing was changed.";
    }
}
