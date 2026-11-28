{{--
    The Products list: one console table captioned "Products". J and K move
    between rows, Enter goes to the row's link (resources/console/table-keys.ts).
    "Add a product" opens the full-page form. Story 2.4 adds chips and search.
    A member without the page's capability never sees this view:
    GuardedByCapability swaps in shared::refused-page.
--}}
<x-filament-panels::page>
    @php($products = $this->getProducts())

    <div class="console-table-scroll" data-console-table>
        <table class="console-table">
            <caption>
                Products, {{ count($products) }} shown.
                <span class="console-table-keys">J and K move between rows, Enter goes to the row's link.</span>
            </caption>
            <thead>
                <tr>
                    <th scope="col">SKU</th>
                    <th scope="col">Product</th>
                    <th scope="col">Range</th>
                    <th scope="col">Status</th>
                    <th scope="col">Active supplier</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($products as $product)
                    <tr wire:key="product-{{ $product->id }}" data-row tabindex="-1">
                        <th scope="row"><a class="console-link" href="{{ $this->productUrl($product->id) }}">{{ $product->sku }}</a></th>
                        <td>{{ $product->name }}</td>
                        <td>{{ $product->rangeName }}</td>
                        <td><span class="console-status">{{ $product->statusLabel }}</span> <span class="console-muted">Not on sale</span></td>
                        <td>{{ $product->activeSupplierWords() }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">No Product yet.{{ $this->canRecord() ? ' Add one with "Add a product".' : '' }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
