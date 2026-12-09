{{--
    The builder's right side (2026-12-09): the next step while nothing is
    chosen, then the custom report itself, exactly as it will be saved (the
    same x-donor-reports.special-snapshot the saved page shows), with the
    switched-off parts left out.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $preview = $this->preview;
    $snapshot = $preview['snapshot'];
    $chosenProgram = $this->programId === null ? null : $this->programs->firstWhere('id', $this->programId);
    $label = fn (string $ym): string => \Carbon\CarbonImmutable::createFromFormat('!Y-m', $ym)->translatedFormat('M Y');
    $shown = $snapshot === null ? null : [...$snapshot, 'proposals' => array_map(fn (array $block): array => $this->shownBlock($block), $snapshot['proposals'])];
@endphp

<div class="flex min-w-0 flex-col gap-4" wire:loading.class="opacity-60" wire:target="chooseProgram,toggleProposal,pickMonth,quickRange,toggleIndicator,toggleCenter,togglePart" data-builder-sheet>
    {{-- A short spoken summary instead of re-reading the whole report after every click. --}}
    <p class="sr-only" aria-live="polite">{{ $fromMonth !== '' && $toMonth !== '' && $anchorMonth === '' ? __('donor_reports.special.step_months').': '.$label($fromMonth).' – '.$label($toMonth).' · '.__('donor_reports.special.step_proposals').': '.$this->chosen->count() : '' }}</p>

    @if ($chosenProgram === null || $this->chosen->isEmpty())
        @php
            $step = $chosenProgram === null ? 'program' : 'proposal';
        @endphp
        <div class="grid place-items-center gap-2 rounded-panel border border-dashed border-secondary-light bg-white px-6 py-16 text-center dark:border-line dark:bg-surface-1" data-test="special-empty-step">
            <span class="grid size-10 place-items-center rounded-full bg-primary text-lg font-bold text-white">{{ $step === 'program' ? 1 : 2 }}</span>
            <h2 class="text-lg font-bold">{{ __('donor_reports.special.empty.'.$step.'_title') }}</h2>
            <p class="text-sm {{ $muted }}">{{ __('donor_reports.special.empty.'.$step.'_body') }}</p>
        </div>
    @elseif ($preview['error'] !== null)
        <p class="rounded-panel border border-panel-border bg-white px-4 py-3 text-sm dark:border-line dark:bg-surface-1" role="alert" data-preview-error>{{ $preview['error'] }}</p>
    @elseif ($shown !== null)
        <x-donor-reports.special-snapshot :snapshot="$shown" :show-finance="$this->canSeeMoney"
            :title="filled($title) ? $title : __('donor_reports.special.default_title', ['donor' => $this->chosen->first()->donor?->name, 'period' => $label($fromMonth).' – '.$label($toMonth)])"
            :audience="$audience" :due-on="$dueOn !== '' ? $dueOn : null" />
    @endif
</div>
