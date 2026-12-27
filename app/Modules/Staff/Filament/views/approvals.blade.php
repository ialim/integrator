{{--
    The Approvals page: the changes that wait for a second person, oldest
    first, the latest that ended, and one opened beside them. For whoever
    asked, Approve and Decline are dashed and off, with the reason beside
    them, focusable and read with each (UX-DR29). Opening a request, and
    every decision, moves focus to its heading. A kind can keep Approve off
    until the person has done something first; Decline then stays on.
--}}
<x-filament-panels::page>
    <x-shared::focus-listener />
    @php($waiting = $this->waiting())
    @php($ended = $this->ended())
    @php($approval = $this->openedAmong($waiting))

    <div class="console-notice-region" role="status" aria-live="polite">
        @if ($notice)
            <p @class(['console-notice', 'console-notice-refused' => $noticeIsRefusal])>{{ $notice }}</p>
        @endif
    </div>

    <div class="console-queue">
        <div>
            <section class="console-panel" aria-labelledby="approvals-waiting-heading">
                <h2 id="approvals-waiting-heading" class="console-panel-heading">Waiting for a second person</h2>
                @if ($waiting === [])
                    <p data-none-waiting>Nothing is waiting.</p>
                @else
                    <ol class="console-queue-list" aria-labelledby="approvals-waiting-heading">
                        @foreach ($waiting as $item)
                            @php($words = $this->wordsOf($item))
                            <li wire:key="waiting-{{ $item->id }}">
                                <button type="button" class="console-queue-item" wire:click="open('{{ $item->id }}')" @if ($item->id === $approval?->id) aria-current="true" @endif>
                                    <span class="console-queue-name">{{ $words->name }}</span>
                                    <span>Asked by {{ $this->isOwn($item) ? 'you' : $item->requestedByName.', '.$item->requestedByRole }}</span>
                                    <span class="console-muted">Waiting {{ lcfirst($item->ageWords()) }}. {{ $words->rule }}.</span>
                                </button>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>

            <section class="console-panel" aria-labelledby="approvals-ended-heading">
                <h2 id="approvals-ended-heading" class="console-panel-heading">No longer waiting</h2>
                @if ($ended === [])
                    <p>No request has ended yet.</p>
                @else
                    <ol class="console-queue-list" aria-labelledby="approvals-ended-heading">
                        @foreach ($ended as $item)
                            <li wire:key="ended-{{ $item->id }}">
                                <button type="button" class="console-queue-item" wire:click="open('{{ $item->id }}')" @if ($item->id === $approval?->id) aria-current="true" @endif>
                                    <span class="console-queue-name">{{ $this->wordsOf($item)->name }}</span>
                                    <span>{{ $item->outcomeWords() }}</span>
                                    <span class="console-muted">Asked by {{ $this->isOwn($item) ? 'you' : $item->requestedByName.', '.$item->requestedByRole }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        </div>

        @if ($approval !== null)
            @php($words = $this->wordsOf($approval))
            <section class="console-panel" aria-labelledby="approval-heading" data-opened="{{ $approval->id }}" wire:key="opened-{{ $approval->id }}">
                <h2 id="approval-heading" class="console-panel-heading console-breaks" tabindex="-1">{{ $words->title }}</h2>
                <p data-outcome><strong>{{ $approval->outcomeWords() }}</strong></p>

                <dl class="console-facts">
                    <div><dt>Asked by</dt><dd>{{ $approval->requestedByName }}, {{ $approval->requestedByRole }}, {{ $approval->askedWhen() }}</dd></div>
                    <div><dt>Reason</dt><dd class="console-breaks">{{ $approval->reason }}</dd></div>
                    @foreach ($words->facts as $label => $value)
                        <div><dt>{{ $label }}</dt><dd class="console-breaks">{{ $value }}</dd></div>
                    @endforeach
                    @if ($approval->isWaiting())
                        <div><dt>Lapses</dt><dd>{{ ucfirst($approval->lapsesWhen()) }}, if nobody decides it</dd></div>
                    @elseif ($approval->closingNote !== null)
                        <div><dt>{{ $approval->isDeclined() ? 'Why it was declined' : ($approval->isLapsed() ? 'Why it lapsed' : 'The approver\'s note') }}</dt><dd class="console-breaks" data-closing-note>{{ $approval->closingNote }}</dd></div>
                    @endif
                </dl>

                @if ($words->link !== null)
                    <p><a class="console-link" href="{{ $words->link['url'] }}" data-change-link>{{ $words->link['label'] }}</a></p>
                @endif

                @if ($approval->isWaiting())
                    <h3 class="console-queue-subheading">What approving it does</h3>
                    <ul class="console-dialog-list">
                        @foreach ($words->effects as $effect)
                            <li>{{ $effect }}</li>
                        @endforeach
                    </ul>
                    @if ($words->beforeAndAfter !== null)
                        <x-shared::before-and-after id="approval-before-and-after" :table="($words->beforeAndAfter)()" />
                    @endif
                @endif

                <h3 class="console-queue-subheading">Why two people</h3>
                <p>{{ $words->why }}</p>

                @if ($approval->isWaiting() && $this->isOwn($approval))
                    <div class="console-row-actions console-approve-actions">
                        <button type="button" class="console-button-off" aria-disabled="true" aria-describedby="approval-off-why">Approve the change…</button>
                        <button type="button" class="console-button-off" aria-disabled="true" aria-describedby="approval-off-why">Decline…</button>
                        {{ ($this->withdrawAction)(['approval' => $approval->id]) }}
                    </div>
                    <p id="approval-off-why" class="console-off-reason" tabindex="0">{{ $this->offBecause($approval) }}</p>
                @elseif ($approval->isWaiting())
                    @php($notYet = $this->notYetBecause($approval))
                    <div class="console-row-actions console-approve-actions">
                        @if ($notYet === null)
                            {{ ($this->approveAction)(['approval' => $approval->id]) }}
                        @else
                            <button type="button" class="console-button-off" aria-disabled="true" aria-describedby="approval-not-yet-why" data-not-yet>Approve the change…</button>
                        @endif
                        {{ ($this->declineAction)(['approval' => $approval->id]) }}
                    </div>
                    @if ($notYet !== null)
                        <p id="approval-not-yet-why" class="console-off-reason" tabindex="0">{{ $notYet }}</p>
                    @endif
                @endif
            </section>
        @elseif ($opened !== '')
            <section class="console-panel" aria-labelledby="approval-heading" data-not-found>
                <h2 id="approval-heading" class="console-panel-heading" tabindex="-1">That request was not found</h2>
                <p>The link may be wrong, or it is a request you cannot see. Choose one from the list to open it.</p>
            </section>
        @endif
    </div>
</x-filament-panels::page>
