{{-- The refusals of a dialog's last save, at its top: each links to its field, and focus lands here. --}}
<x-shared::error-summary :errors="$getLivewire()->dialogRefusals($dialog)" :attempt="$getLivewire()->failedSaves" />
