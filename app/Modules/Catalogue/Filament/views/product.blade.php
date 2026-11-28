{{--
    One Product's full-page form, or the same form adding one. The error
    summary first (focused after a failed save), then links to the five
    sections, each a region named by its heading. Every field's label says
    "needed" or "Optional" in words. The fields sit inside the console's main
    content, so the session-draft hook keeps what was typed if the session
    ends (resources/console/session.ts).

    Lifecycle and cost has no fields: its state, the Supplier Costs table
    (Supplier | Cost | Set on | Active) with "Set a cost…", and the Active
    Supplier and Platform Markup as text with "Admin sets this", no padlock
    and no control (UX-DR29).

    Finance reads every value as text, with no fields and no buttons.
--}}
<x-filament-panels::page>
    @php($product = $this->record())
    @php($canRecord = $this->canRecord())
    @php($sections = \App\Modules\Catalogue\Filament\ProductPage::SECTIONS)
    @php($forms = ['identity' => 'identityForm', 'measures' => 'measuresForm', 'returns' => 'returnsForm', 'content' => 'contentForm'])
    @php($facts = $canRecord ? [] : $this->facts($product))

    <div class="console-notice-region" role="status" aria-live="polite">
        @if ($notice)
            <p @class(['console-notice', 'console-notice-refused' => $noticeIsRefusal])>{{ $notice }}</p>
        @endif
    </div>

    <x-shared::error-summary :errors="$this->errorSummary()" :attempt="$failedSaves" />

    <nav class="console-sections" aria-label="Sections">
        <ul>
            @foreach ($sections as $id => $heading)
                <li><a class="console-link" href="#product-{{ $id }}-heading">{{ $heading }}</a></li>
            @endforeach
        </ul>
    </nav>

    <form wire:submit="save" novalidate data-product-form>
        @foreach ($sections as $id => $heading)
            @if ($id === 'lifecycle')
            <section class="console-panel console-form-section" aria-labelledby="product-lifecycle-heading" data-lifecycle>
                <h2 id="product-lifecycle-heading" class="console-panel-heading">Lifecycle and cost</h2>

                <dl class="console-facts">
                    <div><dt>Status</dt><dd><span class="console-status">{{ $product->statusLabel ?? 'Draft' }}</span> Not on sale.</dd></div>
                </dl>

                @if ($product === null)
                    <p class="console-muted">Save the draft first. Its Supplier Costs are set here once it is saved.</p>
                @else
                    <div class="console-table-scroll">
                        <table class="console-table">
                            <caption>Supplier Costs, in US dollars</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Supplier</th>
                                    <th scope="col" class="console-num">Cost</th>
                                    <th scope="col">Set on</th>
                                    <th scope="col">Active</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($product->costs as $cost)
                                    <tr wire:key="cost-{{ $cost->id }}">
                                        <th scope="row">{{ $cost->supplierName }}</th>
                                        <td class="console-num">{{ $cost->words() }}</td>
                                        <td>{{ $this->dateWords($cost->setOn) }}</td>
                                        <td>{{ $cost->isActive ? 'Active' : 'No' }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4">No Supplier Cost yet.{{ $this->canRecord() ? ' Set one with "Set a cost…".' : '' }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($this->canRecord())
                        <div class="console-row-actions console-after-table">
                            {{ $this->setCostAction }}
                        </div>
                    @endif
                @endif

                <dl class="console-facts" data-admins-values>
                    <div>
                        <dt>Active Supplier</dt>
                        <dd data-active-supplier>{{ $product?->activeSupplierWords() ?? 'None yet' }} <span class="console-muted">{{ \App\Modules\Catalogue\Filament\ProductPage::ADMIN_SETS_THIS }}</span></dd>
                    </div>
                    <div>
                        <dt>Platform Markup</dt>
                        <dd data-platform-markup>{{ $product?->markupFrom() ?? 'From its range, once saved' }} <span class="console-muted">{{ \App\Modules\Catalogue\Filament\ProductPage::ADMIN_SETS_THIS }}</span></dd>
                    </div>
                </dl>
            </section>
            @else
                <section class="console-panel console-form-section" aria-labelledby="product-{{ $id }}-heading">
                    <h2 id="product-{{ $id }}-heading" class="console-panel-heading">{{ $heading }}</h2>
                    @if ($id === 'returns')
                        <p class="console-muted">These answers decide what a business can return for a change of mind, and whether a serial number is asked at dispatch. Each is needed before the Product can go live.</p>
                    @elseif ($id === 'content')
                        <p class="console-muted">Images and stock come later.</p>
                    @endif

                    @if ($canRecord)
                        {{ $this->{$forms[$id]} }}
                    @else
                        <dl class="console-facts console-facts-grid">
                            @foreach ($facts[$id] ?? [] as [$label, $words])
                                <div><dt>{{ $label }}</dt><dd>{{ $words }}</dd></div>
                            @endforeach
                        </dl>
                    @endif
                </section>
            @endif
        @endforeach

        @if ($canRecord)
            <div class="console-form-actions">
                <button type="submit" class="console-button" data-save-draft>Save the draft</button>
                <span class="console-muted">Saving a draft needs only the SKU, the name and the range. Every change is recorded with your name.</span>
            </div>
        @endif
    </form>
</x-filament-panels::page>
