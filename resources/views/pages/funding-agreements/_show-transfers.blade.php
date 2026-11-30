{{-- The money that really moved under this agreement, each transfer with the installment it pays. --}}
<x-ui.panel as="section" :clip="false" aria-labelledby="transfers-heading" data-transfers>
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-panel-border px-5 py-4">
        <div class="flex min-w-0 items-center gap-2">
            <h2 id="transfers-heading" class="text-lg font-bold tracking-tight {{ $inkText }}">{{ __('funding_agreements.transfers') }}</h2>
            <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $this->transfers->count() }}</span>
        </div>
        @if ($this->transfers->isNotEmpty())
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ route('transfers.index', ['agreement' => $agreement->id]) }}" wire:navigate class="text-xs font-semibold underline-offset-4 hover:underline {{ $inkText }}" data-transfers-ledger-link>{{ __('funding_agreements.open_in_transfers_ledger') }}</a>
                <x-ui.button size="sm" icon="arrow-down-tray" class="min-h-10 touch-manipulation" wire:click="exportTranchesCsv" wire:loading.attr="disabled" wire:target="exportTranchesCsv" data-test="export-csv">{{ __('finance_tables.export_csv') }}</x-ui.button>
            </div>
        @endif
    </div>

    <x-proposals.partner-note :partner="$proposal->mainPartner" for="transfers" class="px-5 pt-3 text-sm" />

    @if ($this->transfers->isEmpty())
        <div class="p-5">
            <x-ui.empty-state class="rtl:[&_svg]:-scale-x-100" icon="arrow-right-circle" :heading="__('funding_agreements.no_transfers_yet')" :body="__('funding_agreements.transfers_empty_body')" />
        </div>
    @else
        <x-funding.tranche-table class="p-2" party="installment" :transfers="$this->transfers" :caption="__('funding_agreements.transfers_of_name', ['name' => $donor->name.' · '.$proposal->name])" editable />
    @endif
</x-ui.panel>
