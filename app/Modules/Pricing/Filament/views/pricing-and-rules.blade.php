{{--
    The Pricing and rules page: the margin floor, then the VAT rate with the
    change of it that waits for a second person, then one console table
    captioned "Platform Markup by Product Range". While a VAT change waits,
    its button is off, dashed, with the reason beside it (UX-DR29). J and K
    move between rows, Enter goes to the row's first button
    (resources/console/table-keys.ts).

    A member who cannot change these sees the same values under the line
    "Set by an Admin. Only an Admin can change these." and no change buttons;
    nothing is shown disabled. A member without the page's capability never
    sees this view: GuardedByCapability swaps in shared::refused-page.
--}}
<x-filament-panels::page>
    <x-shared::focus-listener />
    @php($ranges = $this->getRanges())
    @php($markups = $this->getMarkups())
    @php($floor = $this->getFloor())
    @php($manageRanges = $this->canManageRanges())
    @php($manageRules = $this->canManageRules())

    <div class="console-notice-region" role="status" aria-live="polite">
        @if ($notice)
            <p @class(['console-notice', 'console-notice-refused' => $noticeIsRefusal])>{{ $notice }}</p>
        @endif
    </div>

    <section class="console-panel" aria-labelledby="pricing-markups-heading">
        <h2 id="pricing-markups-heading" class="console-panel-heading">Markups and the floor</h2>
        @unless ($manageRanges || $manageRules)
            <p class="console-muted" data-read-only>{{ \App\Modules\Pricing\Filament\PricingAndRules::READ_ONLY }}</p>
        @endunless

        <dl class="console-facts">
            <div>
                <dt>Margin floor</dt>
                <dd data-margin-floor>{{ $floor->words() }} over Supplier Cost. No price before VAT may fall below it.</dd>
            </div>
        </dl>
        <div class="console-row-actions">
            @if ($manageRules)
                {{ $this->floorAction }}
            @endif
            {{ $this->floorHistoryAction }}
        </div>
    </section>

    @php($vat = $this->getVatRate())
    @php($waitingVat = $this->waitingVatRequest())
    @php($refusedVat = $waitingVat === null ? $this->refusedVatRequest() : null)
    <section class="console-panel" aria-labelledby="pricing-vat-heading" data-vat>
        <h2 id="pricing-vat-heading" class="console-panel-heading" tabindex="-1">VAT</h2>
        <dl class="console-facts">
            <div>
                <dt>VAT rate</dt>
                <dd data-vat-rate>{{ $vat->words() }}, included in every Selling Price.</dd>
            </div>
        </dl>
        <p class="console-muted">An Admin asks for a change. It is made only when a Finance member or another Admin agrees.</p>

        @if ($waitingVat !== null)
            @php($words = $this->vatRequestWords($waitingVat))
            <div data-vat-waiting>
                <h3 class="console-queue-subheading">{{ $this->isOwnVatRequest($waitingVat) ? 'Your change is waiting for a second person' : 'A change is waiting for a second person' }}</h3>
                <p><strong>{{ $words->title }}</strong></p>
                <p>Asked by {{ $waitingVat->requestedByName }} {{ $waitingVat->askedWhen() }}. The VAT rate has not changed. The request lapses {{ $waitingVat->lapsesWhen() }}.</p>
                <x-shared::before-and-after id="pricing-vat-before-and-after" :table="($words->beforeAndAfter)()" />
                @if ($this->isOwnVatRequest($waitingVat))
                    <div class="console-row-actions console-approve-actions">
                        {{ ($this->withdrawVatAction)(['approval' => $waitingVat->id]) }}
                    </div>
                @elseif ($this->canDecideVat())
                    <p><a class="console-link" href="{{ $this->vatApprovalUrl($waitingVat) }}">Open it on the Approvals page</a></p>
                @endif
            </div>
        @elseif ($refusedVat !== null)
            <div data-vat-refused>
                <h3 class="console-queue-subheading">{{ $refusedVat->isDeclined() ? 'Your change was declined' : 'Your change lapsed' }}</h3>
                <p><strong>{{ $this->vatRequestWords($refusedVat)->title }}</strong></p>
                <p>{{ $refusedVat->outcomeWords() }}. The VAT rate was not changed by it, and you can ask again.</p>
                <dl class="console-facts">
                    <div><dt>{{ $refusedVat->isDeclined() ? 'The reason' : 'Why' }}</dt><dd class="console-breaks">{{ $refusedVat->closingNote }}</dd></div>
                </dl>
            </div>
        @endif

        <div class="console-row-actions console-approve-actions">
            @if ($this->canRequestVat())
                @if ($waitingVat === null)
                    {{ $this->vatAction }}
                @else
                    <button type="button" class="console-button-off" aria-disabled="true" aria-describedby="pricing-vat-off-why">Change the VAT rate…</button>
                @endif
            @endif
            {{ $this->vatHistoryAction }}
        </div>
        @if ($waitingVat !== null && $this->canRequestVat())
            <p id="pricing-vat-off-why" class="console-off-reason" tabindex="0">Off because a change already waits for a second person. Only one waits at a time.</p>
        @endif
    </section>

    <div class="console-table-scroll" data-console-table>
        <table class="console-table">
            <caption>
                Platform Markup by Product Range
                <span class="console-table-keys">J and K move between rows, Enter goes to the row's buttons.</span>
            </caption>
            <thead>
                <tr>
                    <th scope="col">Product Range</th>
                    <th scope="col">Compliance</th>
                    <th scope="col" class="console-num">Markup</th>
                    <th scope="col" class="console-num">Products</th>
                    <th scope="col">Status</th>
                    <th scope="col">Changes</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($ranges as $range)
                    <tr wire:key="range-{{ $range->id }}" data-row tabindex="-1">
                        <th scope="row">{{ $range->name }}</th>
                        <td>{{ $range->complianceLabel }}</td>
                        <td class="console-num">{{ isset($markups[$range->id]) ? $markups[$range->id]->words() : 'Not set' }}</td>
                        <td class="console-num">{{ $range->productCount }}</td>
                        <td><span @class(['console-status', 'console-status-active' => ! $range->isRetired, 'console-status-deactivated' => $range->isRetired])>{{ $range->statusLabel }}</span></td>
                        <td>
                            <span class="console-row-actions">
                                @unless ($range->isRetired)
                                    @if ($manageRules)
                                        {{ ($this->markupAction)(['range' => $range->id]) }}
                                    @endif
                                    @if ($manageRanges)
                                        {{ ($this->renameAction)(['range' => $range->id]) }}
                                        {{ ($this->complianceAction)(['range' => $range->id]) }}
                                        {{ ($this->retireAction)(['range' => $range->id]) }}
                                    @endif
                                @endunless
                                {{-- Read-only: who changed the range or its markup, when and why, from the audit trail. --}}
                                {{ ($this->historyAction)(['range' => $range->id]) }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">No Product Range yet.{{ $manageRanges ? ' Add one with "Add a Product Range".' : '' }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
