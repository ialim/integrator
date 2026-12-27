{{--
    The Platform Rate page: a change that waits for a second person, the rate in force and its buttons, the rules that
    hold for a change, and the history. "Reconfirm the rate" is one button
    whatever its state, so focus stays on it when a press turns it off: then
    it is dashed, with its reason beside it, focusable and read with it
    (UX-DR29). Operations sees one line instead of the buttons.
--}}
<x-filament-panels::page>
    <x-shared::focus-listener />
    @php($rate = $this->rateToShow())
    @php($lines = $this->historyLines())
    @php($total = $this->historyCount())
    @php($offBecause = $this->reconfirmOffBecause($rate))
    @php($waiting = $this->waitingRequest())
    @php($refused = $this->lastRefusedRequest($rate))

    <div class="console-notice-region" role="status" aria-live="polite">
        @if ($notice)
            <p @class(['console-notice', 'console-notice-refused' => $noticeIsRefusal])>{{ $notice }}</p>
        @endif
    </div>

    @if ($waiting !== null)
        @php($words = $this->requestWords($waiting))
        <section class="console-panel" aria-labelledby="platform-rate-waiting-heading" data-waiting-request>
            <h2 id="platform-rate-waiting-heading" class="console-panel-heading">
                {{ $this->isOwnRequest($waiting) ? 'Your change is waiting for a second person' : 'A change is waiting for a second person' }}
            </h2>
            <p><strong>{{ $words->title }}</strong></p>
            <p>Asked by {{ $waiting->requestedByName }} {{ $waiting->askedWhen() }}. The rate has not changed. The request lapses {{ $waiting->lapsesWhen() }}, or as soon as another rate goes in force.</p>
            <x-shared::before-and-after id="platform-rate-before-and-after" :table="($words->beforeAndAfter)()" />
            @if ($this->isOwnRequest($waiting))
                <div class="console-row-actions console-approve-actions">
                    {{ ($this->withdrawAction)(['approval' => $waiting->id]) }}
                </div>
            @elseif ($this->canDecideRequests())
                <p><a class="console-link" href="{{ $this->approvalUrl($waiting) }}">Open it on the Approvals page</a></p>
            @endif
        </section>
    @elseif ($refused !== null)
        <section class="console-panel" aria-labelledby="platform-rate-refused-heading" data-refused-request>
            <h2 id="platform-rate-refused-heading" class="console-panel-heading">{{ $refused->isDeclined() ? 'Your change was declined' : 'Your change lapsed' }}</h2>
            <p><strong>{{ $this->requestWords($refused)->title }}</strong></p>
            <p>{{ $refused->outcomeWords() }}. The rate was not changed by it, and you can ask again.</p>
            <dl class="console-facts">
                <div><dt>{{ $refused->isDeclined() ? 'The reason' : 'Why' }}</dt><dd class="console-breaks">{{ $refused->closingNote }}</dd></div>
            </dl>
        </section>
    @endif

    <section class="console-panel" aria-labelledby="platform-rate-heading">
        <h2 id="platform-rate-heading" class="console-panel-heading" tabindex="-1">In force now</h2>
        @if ($rate === null)
            <p data-no-rate>No rate is set yet.</p>
        @else
            <p class="console-rate" data-rate>{{ $rate->words() }}</p>
            <dl class="console-facts">
                <div><dt>Source</dt><dd class="console-breaks">{{ $rate->source }}</dd></div>
                <div><dt>Spread</dt><dd>{{ $rate->spreadWords() }}</dd></div>
                <div><dt>Last confirmed</dt><dd>{{ $rate->confirmedWords() }}</dd></div>
                <div><dt>Age</dt><dd data-rate-age>{{ $rate->ageWords() }}</dd></div>
            </dl>
        @endif

        @if ($this->canSetRate())
            <div class="console-row-actions console-approve-actions">
                <button
                    type="button"
                    id="platform-rate-reconfirm"
                    wire:key="platform-rate-reconfirm"
                    wire:click="reconfirm"
                    @class(['console-button' => $offBecause === null, 'console-button-off' => $offBecause !== null])
                    @if ($offBecause !== null) aria-disabled="true" aria-describedby="platform-rate-off-why" @endif
                >Reconfirm the rate</button>
                {{ $this->changeAction }}
            </div>
            @if ($offBecause !== null)
                <p id="platform-rate-off-why" class="console-off-reason" tabindex="0">{{ $offBecause }}</p>
            @endif
        @else
            <p class="console-muted" data-read-only>{{ \App\Modules\Pricing\Filament\PlatformRatePage::READ_ONLY }}</p>
        @endif
    </section>

    <section class="console-panel" aria-labelledby="platform-rate-rules-heading">
        <h2 id="platform-rate-rules-heading" class="console-panel-heading">The rules</h2>
        <ul class="console-dialog-list">
            <li>Reconfirm the rate each business day. Changing it counts as that day's reconfirmation.</li>
            <li>Change it when the market has moved more than ₦5 from the rate in force.</li>
            <li>A change above 3% waits on the Approvals page for a second person. Whoever asked cannot approve it, and it lapses at the end of the day.</li>
            <li>All of a day's changes count together towards the 3%. The count starts again from a rate that a second person approved or an Admin overrode.</li>
            <li>A change above 10% is refused as a probable typing error. Only an Admin can override that, with a reason.</li>
        </ul>
    </section>

    <section class="console-panel" aria-labelledby="platform-rate-history-heading">
        <h2 id="platform-rate-history-heading" class="console-panel-heading">History</h2>
        @if ($lines === [])
            <p>Nothing is recorded yet.</p>
        @else
            <div class="console-table-scroll" role="region" aria-labelledby="platform-rate-history-heading" tabindex="0">
                <table class="console-table console-papers-table">
                    <caption class="sr-only">Every change and reconfirmation of the Platform Rate, newest first</caption>
                    <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">By</th>
                            <th scope="col">What</th>
                            <th scope="col" class="console-num">Rate</th>
                            <th scope="col" class="console-num">Change</th>
                            <th scope="col">Second person</th>
                            <th scope="col">Source and spread</th>
                            <th scope="col">Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr wire:key="rate-line-{{ $line->id }}">
                                <td>{{ $line->when }}</td>
                                <td>{{ $line->who }}</td>
                                <td>{{ $line->what }}</td>
                                <td class="console-num">{{ $line->rate }}</td>
                                <td class="console-num">{{ $line->change }}</td>
                                <td>{{ $line->secondPerson }}</td>
                                <td class="console-breaks">{{ $line->source }} <span class="console-muted">Spread {{ $line->spread }}</span></td>
                                <td class="console-breaks">{{ $line->reason ?? 'None asked for' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if (count($lines) < $total)
                <div class="console-row-actions console-after-table">
                    <button type="button" class="console-button-secondary" wire:click="showOlderLines">Show older lines</button>
                    <span class="console-muted">Showing {{ count($lines) }} of {{ $total }}.</span>
                </div>
            @endif
            <p class="console-muted console-after-table">Nobody can edit or delete a line. A correction is a new line.</p>
        @endif
    </section>
</x-filament-panels::page>
