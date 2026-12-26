{{-- The refusals of a bank details dialog's last save, at its top: each links to its field, and focus lands here. --}}
<x-shared::error-summary :errors="$getLivewire()->bankRefusals()" :attempt="$getLivewire()->failedBankSaves" />
