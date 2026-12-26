{{--
    A Supplier's bank details. Admin and Finance read them masked, with the
    change that waits for Finance and its state in words. Operations gets one
    line, and nothing else is sent (AD-27). The change button is off, dashed,
    with its reason beside it, while a change waits (UX-DR29).
--}}
<section class="console-panel" aria-labelledby="supplier-bank-heading" data-bank-details>
    <h2 id="supplier-bank-heading" class="console-panel-heading" tabindex="-1">Bank details</h2>

    @if (! $this->canShowBankDetails())
        <p data-bank-standing>{{ $this->bankStandingWords() }}</p>
    @else
        @php($inForce = $this->bankDetailsInForce())
        @php($request = $this->waitingBankRequest())
        @php($refusedRequest = $request === null ? $this->refusedBankRequest() : null)

        <p data-bank-standing>{{ $this->bankStandingWords() }}</p>

        @if ($request !== null)
            @php($asked = $this->waitingBankDetails($request))
            <div data-bank-waiting>
                <h3 class="console-queue-subheading">Waiting for Finance</h3>
                <p>Asked by {{ $request->requestedByName }} {{ $request->askedWhen() }}. Nothing has changed yet. The request lapses {{ $request->lapsesWhen() }}.</p>
                @include('catalogue::masked-bank-details', ['masked' => $asked])
                <div class="console-row-actions console-approve-actions">
                    @if ($asked->isReadable)
                        <button type="button" class="console-button-secondary" wire:click="mountAction('showBankDetails', { details: '{{ $asked->id }}' })">Show full details…<span class="sr-only"> waiting for Finance</span></button>
                    @endif
                    @if ($request->requestedBy === $this->viewerId())
                        {{ ($this->withdrawBankDetailsAction)(['approval' => $request->id]) }}
                    @endif
                </div>
                @if ($this->bankApprovalUrl() !== null)
                    <p>Show them in full and check them. Then <a class="console-link" href="{{ $this->bankApprovalUrl() }}">decide on the Approvals page</a>.</p>
                @endif
            </div>
        @elseif ($refusedRequest !== null)
            <div data-bank-refused>
                <h3 class="console-queue-subheading">{{ $refusedRequest->isDeclined() ? 'Your change was declined' : 'Your change lapsed' }}</h3>
                <p>{{ $refusedRequest->outcomeWords() }}. The bank details were not changed by it, and you can ask again.</p>
                <dl class="console-facts">
                    <div><dt>{{ $refusedRequest->isDeclined() ? 'The reason' : 'Why' }}</dt><dd class="console-breaks">{{ $refusedRequest->closingNote }}</dd></div>
                </dl>
            </div>
        @endif

        @if ($inForce !== null)
            <div data-bank-in-force>
                <h3 class="console-queue-subheading">In force now</h3>
                <p class="console-muted">{{ $inForce->approved }}</p>
                @include('catalogue::masked-bank-details', ['masked' => $inForce])
                @if ($inForce->isReadable)
                    <div class="console-row-actions console-approve-actions">
                        <button type="button" class="console-button-secondary" wire:click="mountAction('showBankDetails', { details: '{{ $inForce->id }}' })">Show full details…<span class="sr-only"> in force now</span></button>
                    </div>
                @endif
            </div>
        @endif

        @if ($this->canRequestBankDetails())
            <div class="console-row-actions console-approve-actions">
                @if ($request === null)
                    {{ $this->changeBankDetailsAction }}
                @else
                    <button type="button" class="console-button-off" aria-disabled="true" aria-describedby="supplier-bank-off-why">{{ $inForce === null ? 'Add bank details…' : 'Change bank details…' }}</button>
                @endif
            </div>
            @if ($request !== null)
                <p id="supplier-bank-off-why" class="console-off-reason" tabindex="0">Off because a change already waits for Finance. Only one waits at a time.</p>
            @endif
        @endif
    @endif
</section>
