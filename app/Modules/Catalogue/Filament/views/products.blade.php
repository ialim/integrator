{{--
    The Products list: filter chips with counts and a search box, then one
    console table captioned "Products". J and K move between rows, Enter goes
    to the row's link, / goes to search (resources/console/table-keys.ts).
    "Add a product" opens the full-page form. A member without the page's
    capability never sees this view: GuardedByCapability swaps in
    shared::refused-page.
--}}
<x-filament-panels::page>
    @php($products = $this->getProducts())
    @php($chip = $this->currentChip())
    @php($searched = $this->searched())

    <x-shared::filter-chips label="Show Products" property="chip" :chips="$this->getChips()" :current="$chip" />

    <div class="console-table-tools">
        <label for="products-search" class="console-label">Search by SKU, name, brand or model</label>
        <input
            id="products-search"
            type="search"
            class="console-input"
            wire:model.live.debounce.300ms="search"
            autocomplete="off"
            data-console-search
            data-no-draft
        />
    </div>

    {{-- Tells a screen-reader user what a search or a chip let through, as the list updates. --}}
    <p class="sr-only" role="status" aria-live="polite" data-results-status>{{ $this->resultsWords(count($products)) }}</p>

    <div class="console-table-scroll" data-console-table>
        <table class="console-table">
            <caption>
                Products: {{ \App\Modules\Catalogue\Queries\Products::CHIPS[$chip] }}{{ $searched === '' ? '' : ', matching "'.$searched.'", closest first' }}, {{ count($products) }} shown.
                <span class="console-table-keys">J and K move between rows, Enter goes to the row's link, / goes to search.</span>
            </caption>
            <thead>
                <tr>
                    <th scope="col">SKU</th>
                    <th scope="col">Product</th>
                    <th scope="col">Brand</th>
                    <th scope="col">Model</th>
                    <th scope="col">Status</th>
                    <th scope="col">Active supplier</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($products as $product)
                    <tr wire:key="product-{{ $product->id }}" data-row tabindex="-1">
                        <th scope="row"><a class="console-link" href="{{ $this->productUrl($product->id) }}">{{ $product->sku }}</a></th>
                        <td>{{ $product->name }}</td>
                        <td>{{ $product->brand ?? 'Not given' }}</td>
                        <td>{{ $product->model ?? 'Not given' }}</td>
                        <td>
                            <span @class(['console-status', 'console-status-active' => $product->saleWords() === 'On sale'])>{{ $product->statusLabel }}</span>
                            @if ($product->progress !== null)
                                <span class="console-progress">{{ $product->progress }}</span>
                            @endif
                            <span class="console-muted">{{ $product->saleWords() }}</span>
                        </td>
                        <td>{{ $product->activeSupplierWords() }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">{{ $this->emptyWords() }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
