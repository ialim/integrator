<?php

namespace App\Modules\Catalogue\Filament;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Queries\ProductRow;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Shared\Filament\GuardedByCapability;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The Products list, first in the rail's Catalogue group (FR-12): each
 * Product's SKU, name, range, state and Active Supplier. Operations and
 * Admins add one with "Add a product", which opens the full-page form;
 * Finance reads. Story 2.4 adds the filter chips and search.
 */
#[NeedsCapability(CatalogueCapabilities::VIEW_PRODUCTS)]
final class ProductsPage extends Page
{
    use GuardedByCapability;
    use ManagesProducts;

    public const NOT_FOUND = 'That Product was not found. Reload the Products page and try again.';

    protected static ?string $slug = 'products';

    protected static ?string $title = 'Products';

    protected static ?string $navigationLabel = 'Products';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = ConsoleRail::CATALOGUE;

    protected static ?int $navigationSort = 10;

    protected string $view = 'catalogue::products';

    /**
     * The rail marks Products as the current place on a Product's own page too.
     *
     * @return array<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), ProductPage::getRouteName()];
    }

    public function getSubheading(): string
    {
        $drafts = app(Products::class)->draftCount();

        return ($drafts === 1 ? '1 draft' : "{$drafts} drafts").'. A draft is not on sale.';
    }

    /**
     * @return list<ProductRow>
     */
    public function getProducts(): array
    {
        return app(Products::class)->list();
    }

    public function productUrl(string $id): string
    {
        return ProductPage::getUrl(['product' => $id]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->addAction()];
    }

    public function addAction(): Action
    {
        return Action::make('add')
            ->label('Add a product')
            ->visible(fn (): bool => $this->canRecord())
            ->url(fn (): string => ProductPage::getUrl(['product' => ProductPage::NEW]));
    }
}
