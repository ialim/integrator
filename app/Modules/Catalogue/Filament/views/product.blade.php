{{--
    One Product's full-page form, or the same form adding one. The error
    summary first (focused after a failed save), then links to the five
    sections, each a region named by its heading. Every field's label says
    "needed" or "Optional" in words. The fields sit inside the console's main
    content, so the session-draft hook keeps what was typed if the session
    ends (resources/console/session.ts).

    Lifecycle and cost has no fields: its state (and a quarantine's reason),
    a draft's "Before it can go live" checklist, each line Clear or Needs
    action in words, the lifecycle buttons the status table allows from its
    state, the Supplier Costs table (Supplier | Cost | Set on | Active) with
    "Set a cost…", and the Active Supplier and Platform Markup as text with
    "Admin sets this", no padlock (UX-DR29); an Admin sets a draft's first
    Active Supplier there. The two prices, worked out as the page is read,
    come last, or what is missing for them. An off "Make it active" stays visible and dashed,
    focusable, with its reason beside it, which is focusable too.

    Stock and content ends with the photos panel (product-photos.blade.php).

    An active Product's edit asks for a reason. Finance, and everyone on a
    discontinued Product, reads every value as text.
--}}
<x-filament-panels::page>
    @php($product = $this->record())
    @php($canRecord = $this->canEdit())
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
                    <div>
                        <dt>Status</dt>
                        <dd data-lifecycle-status>
                            <span @class(['console-status', 'console-status-active' => $product?->isOnSale()])>{{ $product->statusLabel ?? 'Draft' }}</span>
                            {{ $product?->saleWords() ?? 'Not on sale' }}.
                        </dd>
                    </div>
                </dl>

                @if ($product?->quarantined)
                    <p class="console-panel console-approval-reason" data-quarantine-reason>
                        <strong>Reason given for quarantining it:</strong> {{ $product->quarantineReason }}
                    </p>
                @endif

                @if ($product?->isDraft())
                    <div data-go-live>
                        <h3 id="product-go-live-heading" class="console-panel-heading">Before it can go live</h3>
                        <p class="console-muted">{{ $product->progressWords() }}.</p>
                        <x-shared::checklist labelledby="product-go-live-heading" :items="$this->goLiveItems($product)" />
                    </div>
                @endif

                @if ($product !== null && $product->state()->lifecycleMoves() !== [])
                    @if ($this->canChangeLifecycle())
                        <div class="console-row-actions console-approve-actions" data-lifecycle-actions>
                            @if ($this->offers(\App\Modules\Catalogue\StatusTables\ProductStatus::ACTIVATE) && ! $product->isReadyToGoLive())
                                <button type="button" class="console-button-off" aria-disabled="true" aria-describedby="product-activate-why" data-activate-off>Make it active</button>
                            @endif
                            @foreach (\App\Modules\Catalogue\Filament\ProductPage::MOVE_ACTIONS as $move => $action)
                                @if ($this->getAction($action)?->isVisible())
                                    {{ $this->{$action.'Action'} }}
                                @endif
                            @endforeach
                        </div>
                        @if ($this->offers(\App\Modules\Catalogue\StatusTables\ProductStatus::ACTIVATE) && ! $product->isReadyToGoLive())
                            <p id="product-activate-why" class="console-off-reason" tabindex="0">{{ $product->offBecause() }}</p>
                        @endif
                    @else
                        <p class="console-muted" data-lifecycle-roles>{{ \App\Modules\Catalogue\Filament\ProductPage::LIFECYCLE_ROLES }}</p>
                    @endif
                @endif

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
                                        <td colspan="4">No Supplier Cost yet.{{ $canRecord ? ' Set one with "Set a cost…".' : '' }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($canRecord)
                        <div class="console-row-actions console-after-table">
                            {{ $this->setCostAction }}
                        </div>
                    @endif
                @endif

                <dl class="console-facts" data-admins-values>
                    <div>
                        <dt>Active Supplier</dt>
                        <dd data-active-supplier>{{ $product?->activeSupplierWords() ?? 'None yet' }} <span class="console-muted">{{ \App\Modules\Catalogue\Filament\ProductPage::ADMIN_SETS_THIS }}</span></dd>
                        @if ($product?->needsFirstActiveSupplier() && $this->canSetActiveSupplier())
                            <dd class="console-row-actions">{{ $this->setActiveSupplierAction }}</dd>
                        @endif
                    </div>
                    <div>
                        <dt>Platform Markup</dt>
                        <dd data-platform-markup>{{ $product?->markupFrom() ?? 'From its range, once saved' }} <span class="console-muted">{{ \App\Modules\Catalogue\Filament\ProductPage::ADMIN_SETS_THIS }}</span></dd>
                    </div>
                </dl>

                @if ($product?->price !== null)
                    <h3 class="console-panel-heading">Price now, for one unit</h3>
                    @if ($product->price->missingWords() !== null)
                        <p data-price-missing>{{ $product->price->missingWords() }}</p>
                    @endif
                    <dl class="console-facts" data-prices>
                        <div>
                            <dt>Wholesale Price, in US dollars</dt>
                            <dd data-wholesale-price>{{ $product->price->wholesaleWords() }}</dd>
                        </div>
                        <div>
                            <dt>Selling Price at the base tier, in naira</dt>
                            <dd data-selling-price>{{ $product->price->sellingWords() }}</dd>
                            @if ($product->price->floorNote() !== null)
                                <dd class="console-muted" data-floor-sets-price>{{ $product->price->floorNote() }}</dd>
                            @endif
                        </div>
                    </dl>
                @endif
            </section>
            @else
                <section class="console-panel console-form-section" aria-labelledby="product-{{ $id }}-heading">
                    <h2 id="product-{{ $id }}-heading" class="console-panel-heading">{{ $heading }}</h2>
                    @if ($id === 'returns')
                        <p class="console-muted">These answers decide what a business can return for a change of mind, and whether a serial number is asked at dispatch. Each is needed before the Product can go live.</p>
                    @elseif ($id === 'content')
                        <p class="console-muted">Stock comes later.</p>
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

                    @if ($id === 'content')
                        @include('catalogue::product-photos')
                    @endif
                </section>
            @endif
        @endforeach

        @if ($canRecord)
            @if ($product?->isActive())
                <section class="console-panel console-form-section" aria-labelledby="product-reason-heading">
                    <h2 id="product-reason-heading" class="console-panel-heading">Reason for the change</h2>
                    {{ $this->reasonForm }}
                </section>
                <div class="console-form-actions">
                    <button type="submit" class="console-button" data-save-changes>Save the changes</button>
                    <span class="console-muted">An active Product's changes need a reason, and it keeps every line of "Before it can go live". Every change is recorded with your name.</span>
                </div>
            @else
                <div class="console-form-actions">
                    <button type="submit" class="console-button" data-save-draft>Save the draft</button>
                    <span class="console-muted">Saving a draft needs only the SKU, the name and the range. Every change is recorded with your name.</span>
                </div>
            @endif
        @endif
    </form>

    @if ($this->canEditPhotos())
        @vite(['resources/console/photos.ts'])
    @endif
</x-filament-panels::page>
