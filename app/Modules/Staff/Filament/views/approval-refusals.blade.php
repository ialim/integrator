{{-- The refusal of a decline without a reason, at the dialog's top: it links to the field, and focus lands here. --}}
<x-shared::error-summary :errors="$getLivewire()->dialogRefusals()" :attempt="$getLivewire()->failedSaves" />
