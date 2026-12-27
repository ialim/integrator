{{-- The refusals of the VAT rate dialog's last save, at its top: each links to its field, and focus lands here. --}}
<x-shared::error-summary :errors="$getLivewire()->vatRefusals()" :attempt="$getLivewire()->failedVatSaves" />
