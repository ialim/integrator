{{--
    Bank details in full, for the one response that follows a reason code.
    Any later request from the page draws this with no details.

    @var \App\Modules\Catalogue\BankDetails\BankDetails|null $details
--}}
@if ($details === null)
    <p>The details are no longer shown. Close this, and show them again if you still need them.</p>
@else
    <dl class="console-facts" data-bank-details-in-full tabindex="-1" x-data x-init="setTimeout(() => $el.focus(), 100)" aria-label="Full bank details">
        <div><dt>Bank</dt><dd class="console-breaks">{{ $details->bankName }}</dd></div>
        <div><dt>Account name</dt><dd class="console-breaks">{{ $details->accountName }}</dd></div>
        <div><dt>Currency</dt><dd>{{ \App\Modules\Catalogue\BankDetails\BankDetails::CURRENCIES[$details->currency] ?? $details->currency }}</dd></div>
        @foreach (['Account number' => $details->accountNumber, 'SWIFT or BIC code' => $details->swift] as $label => $number)
            @if ($number !== null)
                <div
                    x-data="{
                        said: '',
                        timer: null,
                        async copy() {
                            try {
                                await navigator.clipboard.writeText(this.$refs.number.textContent)
                                this.said = 'Copied'
                            } catch {
                                this.said = 'Not copied. Select it and copy it yourself.'
                            }
                            // Only 'Copied' goes by itself: what to do instead stays.
                            clearTimeout(this.timer)
                            if (this.said === 'Copied') {
                                this.timer = setTimeout(() => (this.said = ''), 2000)
                            }
                        },
                    }"
                >
                    <dt>{{ $label }}</dt>
                    <dd class="console-row-actions">
                        <strong class="console-breaks" x-ref="number">{{ $number }}</strong>
                        <button type="button" class="console-button-secondary" x-on:click="copy()"><span x-text="said === 'Copied' ? 'Copied' : 'Copy'">Copy</span><span class="sr-only"> the {{ $label }}</span></button>
                        <span role="status" x-bind:class="said === 'Copied' && 'sr-only'" x-text="said"></span>
                    </dd>
                </div>
            @endif
        @endforeach
        @if ($details->bankAddress !== null)
            <div><dt>Bank's address</dt><dd class="console-breaks">{{ $details->bankAddress }}</dd></div>
        @endif
    </dl>
@endif
