<?php

namespace App\Modules\Catalogue\Filament;

use App\Modules\Catalogue\Capabilities\CatalogueCapabilities;
use App\Modules\Catalogue\Queries\ProductRow;
use App\Modules\Catalogue\Queries\Products;
use App\Modules\Catalogue\StatusTables\ProductStatus;
use App\Modules\Shared\Capabilities\NeedsCapability;
use App\Modules\Shared\Filament\ConsoleRail;
use App\Modules\Shared\Filament\GuardedByCapability;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * The Products list, first in the rail's Catalogue group (FR-12): each
 * Product's SKU, name, brand, model, lifecycle in words (a draft with its
 * "Before it can go live" progress) and Active Supplier, filtered by the
 * chips All, Needs attention (quarantined), Drafts and Discontinued, and
 * searched by SKU, name, brand or model with pg_trgm, so a near SKU or a
 * one-letter typo still finds the Product. Operations and Admins add one
 * with "Add a product", which opens the full-page form; Finance reads.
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

    /** The filter chip in use. */
    #[Url(as: 'show')]
    public string $chip = Products::ALL;

    /** What is searched for, as typed. */
    #[Url(as: 'q')]
    public string $search = '';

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
        $products = app(Products::class);
        $drafts = $products->countIn(ProductStatus::Draft);
        $active = $products->countIn(ProductStatus::Active);
        $quarantined = $products->chipCounts()[Products::NEEDS_ATTENTION];

        return ($drafts === 1 ? '1 draft' : "{$drafts} drafts")
            .", {$active} active"
            .($quarantined === 0 ? '' : ", {$quarantined} quarantined")
            .'. A draft, a quarantined and a discontinued Product are not on sale.';
    }

    /**
     * @return list<ProductRow>
     */
    public function getProducts(): array
    {
        return app(Products::class)->list($this->currentChip(), $this->search);
    }

    /**
     * The chips for the shared filter-chips component, each with its count.
     *
     * @return list<array{key: string, label: string, count: int}>
     */
    public function getChips(): array
    {
        $counts = app(Products::class)->chipCounts();
        $chips = [];

        foreach (Products::CHIPS as $key => $label) {
            $chips[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key]];
        }

        return $chips;
    }

    public function currentChip(): string
    {
        return array_key_exists($this->chip, Products::CHIPS) ? $this->chip : Products::ALL;
    }

    /** The search as the list reads it, for the caption and the empty table. */
    public function searched(): string
    {
        return Products::searchText($this->search);
    }

    /**
     * The results in words, for the polite live region that tells a
     * screen-reader user what a search or a chip let through: "2 Products
     * match "cam".", "Drafts: 1 Product shown.", or the empty words.
     */
    public function resultsWords(int $shown): string
    {
        if ($shown === 0) {
            return $this->emptyWords();
        }

        $count = $shown === 1 ? '1 Product' : "{$shown} Products";
        $chip = $this->currentChip();
        $search = $this->searched();

        if ($search !== '') {
            return "{$count} ".($shown === 1 ? 'matches' : 'match')." \"{$search}\"".($chip === Products::ALL ? '' : ' under '.Products::CHIPS[$chip]).'.';
        }

        return Products::CHIPS[$chip].": {$count} shown.";
    }

    /** What the table says when nothing is let through. */
    public function emptyWords(): string
    {
        $search = $this->searched();

        if ($search !== '') {
            return "No Products match \"{$search}\"".($this->currentChip() === Products::ALL ? '.' : ' under '.Products::CHIPS[$this->currentChip()].'. Choose All to search every Product.');
        }

        return match ($this->currentChip()) {
            Products::NEEDS_ATTENTION => 'No Product needs attention: none is quarantined. Choose All to see every Product.',
            Products::DRAFTS => 'No Product is a draft. Choose All to see every Product.',
            Products::DISCONTINUED => 'No Product is discontinued. Choose All to see every Product.',
            default => 'No Product yet.'.($this->canRecord() ? ' Add one with "Add a product".' : ''),
        };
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
