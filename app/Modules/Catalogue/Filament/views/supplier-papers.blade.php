{{--
    A Supplier's papers: every version on file, its type, version, status and
    expiry in words, and a link that opens it in a new tab. Then the uploads
    on their way, for those who may add papers.

    Adding one is resources/console/papers.ts: the dialog and the rows being
    sent are its own (wire:ignore), and it announces each change politely in
    one status line.
--}}
@php($papers = $this->papers())
@php($canRecordPapers = $this->canRecord())
<section
    class="console-panel"
    aria-labelledby="supplier-papers-heading"
    data-papers
    data-url="{{ route('filament.console.suppliers.papers', ['supplier' => $supplier->id]) }}"
    data-not-arrived="{{ \App\Modules\Catalogue\Actions\CompleteSupplierPaper::NOT_ARRIVED }}"
>
    <h2 id="supplier-papers-heading" class="console-panel-heading" tabindex="-1">Papers</h2>

    @if ($papers === [])
        <p class="console-muted">No papers on file yet.</p>
    @else
        <div class="console-table-scroll">
            <table class="console-table console-papers-table">
                <caption class="sr-only">Papers on file, every version</caption>
                <thead>
                    <tr>
                        <th scope="col">Paper</th>
                        <th scope="col">Version</th>
                        <th scope="col">Status</th>
                        <th scope="col">Expires</th>
                        <th scope="col">File</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($papers as $paper)
                        <tr wire:key="paper-{{ $paper->id }}" data-paper-row="{{ $paper->id }}">
                            <th scope="row">
                                {{ $paper->label }}
                                @if ($paper->signed)
                                    <span class="console-muted">Signed {{ $paper->signed }}</span>
                                @endif
                            </th>
                            <td>Version {{ $paper->version }}</td>
                            <td>
                                @if ($paper->isExpired)
                                    <strong>{{ $paper->status }}</strong>
                                @else
                                    {{ $paper->status }}
                                @endif
                                @if ($paper->withdrawnReason)
                                    <span class="console-muted">Reason: {{ $paper->withdrawnReason }}</span>
                                @endif
                            </td>
                            <td>{{ $paper->expires ?? 'No expiry date' }}</td>
                            <td>
                                {{ $paper->fileWords() }}
                                <span class="console-muted">{{ $paper->added }}</span>
                            </td>
                            <td>
                                <div class="console-row-actions">
                                    <a class="console-link" href="{{ route('filament.console.suppliers.papers.open', ['supplier' => $supplier->id, 'paper' => $paper->id]) }}" target="_blank" rel="noopener noreferrer">Open<span class="sr-only"> {{ $paper->label }}, version {{ $paper->version }}, in a new tab</span></a>
                                    @if ($canRecordPapers && $paper->isCurrent)
                                        <button type="button" class="console-button-secondary" data-paper-open-dialog data-type="{{ $paper->type->value }}" data-name="{{ $paper->name }}" data-label="{{ $paper->label }}">New version…<span class="sr-only"> of {{ $paper->label }}</span></button>
                                        <button type="button" class="console-button-secondary" wire:click="mountAction('withdrawPaper', { paper: '{{ $paper->id }}' })">Withdraw…<span class="sr-only"> {{ $paper->label }}, version {{ $paper->version }}</span></button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($canRecordPapers)
        @php($incoming = $this->incomingPapers())
        @if ($incoming !== [])
            <ul class="console-photo-list" aria-label="Papers not on file yet">
                @foreach ($incoming as $upload)
                    <li class="console-photo" wire:key="paper-upload-{{ $upload->id }}" data-paper-id="{{ $upload->id }}" data-paper-state="{{ $upload->status->value }}">
                        <div class="console-photo-about">
                            <span class="console-photo-name">{{ $upload->label }}</span>
                            <span class="console-muted">{{ $upload->fileName }}, {{ \App\Modules\Catalogue\Queries\ProductImageRow::sizeOf($upload->bytes) }}</span>
                        </div>
                        <p class="console-photo-state" data-paper-words>{{ $upload->words($this->viewerId()) }}</p>
                        @if ($upload->isOver() || $upload->addedBy === $this->viewerId())
                            <div class="console-row-actions">
                                <button type="button" class="console-button-secondary" wire:click="stopPaper('{{ $upload->id }}')">{{ $upload->isOver() ? 'Dismiss' : 'Stop' }}<span class="sr-only"> {{ $upload->label }}</span></button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        <div wire:ignore wire:key="paper-add" data-no-draft>
            <ul class="console-photo-list" aria-label="Papers being sent" data-paper-sending></ul>
            <p class="console-photo-status" role="status" aria-live="polite" data-paper-status></p>
            <button type="button" class="console-button" data-paper-open-dialog>Add a paper…</button>

            <dialog class="console-dialog console-paper-dialog" aria-labelledby="paper-dialog-heading" data-paper-dialog>
                <form method="dialog" data-paper-form novalidate>
                    <h2 id="paper-dialog-heading" class="console-dialog-heading" data-paper-heading>Add a paper</h2>
                    <p class="console-muted">It is checked before it goes on file. A paper of the same type and name becomes its new version; the version before stays listed as Replaced. The Supplier's approval does not change.</p>

                    <div class="console-error-summary" role="group" tabindex="-1" aria-labelledby="paper-summary-heading" data-paper-summary hidden>
                        <h3 id="paper-summary-heading" class="console-error-summary-heading">Nothing was sent</h3>
                        <ul></ul>
                    </div>

                    <label class="console-label" for="paper-type">Paper <span class="console-field-need">needed</span></label>
                    <select id="paper-type" class="console-input" aria-describedby="paper-type-error" data-paper-field="type">
                        <option value="">Choose one</option>
                        @foreach (\App\Modules\Catalogue\Papers\PaperType::cases() as $type)
                            <option
                                value="{{ $type->value }}"
                                @if ($type->needsName()) data-named @endif
                                @if ($type->needsSignedDate()) data-signed @endif
                                @if ($type->needsExpiry()) data-expires @endif
                            >{{ $type->label() }}</option>
                        @endforeach
                    </select>
                    <p id="paper-type-error" class="console-field-error" data-paper-error="type" hidden></p>

                    <div data-paper-when="name" hidden>
                        <label class="console-label" for="paper-name">Name <span class="console-field-need">needed</span></label>
                        <p id="paper-name-hint" class="console-muted">For example, its brand. The same name again is a new version of the same paper.</p>
                        <input id="paper-name" class="console-input" type="text" maxlength="{{ \App\Modules\Catalogue\Actions\AddSupplierPaper::NAME_MAX }}" autocomplete="off" aria-describedby="paper-name-hint paper-name-error" data-paper-field="name">
                        <p id="paper-name-error" class="console-field-error" data-paper-error="name" hidden></p>
                    </div>

                    <div data-paper-when="signed_on" hidden>
                        <label class="console-label" for="paper-signed">Date it was signed <span class="console-field-need">needed</span></label>
                        <input id="paper-signed" class="console-input" type="date" aria-describedby="paper-signed-error" data-paper-field="signed_on">
                        <p id="paper-signed-error" class="console-field-error" data-paper-error="signed_on" hidden></p>
                    </div>

                    <label class="console-label" for="paper-expires">Expiry date <span class="console-field-need" data-paper-expiry-need>Optional</span></label>
                    <p id="paper-expires-hint" class="console-muted">The last day it is valid.</p>
                    <input id="paper-expires" class="console-input" type="date" aria-describedby="paper-expires-hint paper-expires-error" data-paper-field="expires_on">
                    <p id="paper-expires-error" class="console-field-error" data-paper-error="expires_on" hidden></p>

                    <label class="console-label" for="paper-file">File <span class="console-field-need">needed</span></label>
                    <p id="paper-file-hint" class="console-muted">{{ $this->paperLimits() }}</p>
                    <input
                        id="paper-file"
                        class="console-photo-input"
                        type="file"
                        accept="application/pdf,image/jpeg,image/png,image/heic,image/heif,.pdf,.jpg,.jpeg,.png,.heic,.heif"
                        aria-describedby="paper-file-hint paper-file-error"
                        data-paper-field="paper"
                    >
                    <p id="paper-file-error" class="console-field-error" data-paper-error="paper" hidden></p>

                    <div class="console-dialog-actions console-paper-dialog-actions">
                        <button type="submit" class="console-button" data-paper-submit>Upload the paper</button>
                        <button type="button" class="console-button-secondary" data-paper-cancel>Cancel</button>
                    </div>
                </form>
            </dialog>
        </div>
    @endif
</section>
