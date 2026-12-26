{{--
    One set of bank details, masked: the last four digits are read as "ending
    in 4417", never as dots.

    @var \App\Modules\Catalogue\Queries\MaskedBankDetails $masked
--}}
@if ($masked->isReadable)
    <dl class="console-facts">
        <div><dt>Bank</dt><dd class="console-breaks">{{ $masked->bankName }}</dd></div>
        <div><dt>Account name</dt><dd class="console-breaks">{{ $masked->accountName }}</dd></div>
        <div><dt>Currency</dt><dd>{{ $masked->currency }}</dd></div>
        <div>
            <dt>Account number</dt>
            <dd data-masked-number><span aria-hidden="true">•••• {{ $masked->lastFour }}</span><span class="sr-only">ending in {{ $masked->lastFour }}</span></dd>
        </div>
    </dl>
@else
    <p data-bank-unreadable><strong>These details cannot be read here:</strong> {{ \App\Modules\Catalogue\BankDetails\BankDetailsUnreadable::WORDS }}</p>
@endif
