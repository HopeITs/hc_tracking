{{-- The next-step card and, for the MEAL Manager, the four status buttons. Expects $focusCounts and $focus from the page. --}}
@php
    $statTabs = [
        ['key' => 'placement', 'label' => __('report_templates.index.stat_placement')],
        ['key' => 'pending', 'label' => __('report_templates.index.stat_pending')],
        ['key' => 'lines', 'label' => __('report_templates.index.stat_lines')],
        ['key' => 'changes', 'label' => __('report_templates.index.stat_changes')],
    ];
    $nextStep = match (true) {
        ! $this->canBuild => __('report_templates.index.next_read_only'),
        $focusCounts['placement'] > 0 => trans_choice('report_templates.index.next_placement', $focusCounts['placement'], ['count' => $focusCounts['placement']]),
        $focusCounts['pending'] > 0 => trans_choice('report_templates.index.next_pending', $focusCounts['pending'], ['count' => $focusCounts['pending']]),
        $focusCounts['lines'] > 0 => trans_choice('report_templates.index.next_lines', $focusCounts['lines'], ['count' => $focusCounts['lines']]),
        default => __('report_templates.index.next_done'),
    };
@endphp

<div class="mb-4 flex items-start gap-3 rounded-xl border border-secondary-soft bg-white p-4 shadow-card dark:border-transparent dark:bg-surface-1 dark:shadow-raised" data-test="next-step">
    <span class="mt-1 size-2.5 shrink-0 rounded-full bg-primary" aria-hidden="true"></span>
    <div class="min-w-0">
        <p class="type-label text-secondary-medium dark:text-ink-muted">{{ __('report_templates.index.next_step') }}</p>
        <p class="mt-1 font-semibold text-secondary-dark dark:text-ink">{{ $nextStep }}</p>
    </div>
</div>

@if ($this->canBuild)
    <div class="mb-4 flex flex-wrap items-stretch gap-2" data-test="queue-focus-tabs">
        @foreach ($statTabs as $tab)
            <button
                type="button"
                wire:click="setFocus('{{ $tab['key'] }}')"
                wire:key="queue-tab-{{ $tab['key'] }}"
                aria-pressed="{{ $focus === $tab['key'] ? 'true' : 'false' }}"
                data-test="queue-tab-{{ $tab['key'] }}"
                @class([
                    'flex min-h-14 flex-1 basis-40 cursor-pointer items-center gap-3 rounded-xl border px-4 py-2 text-start transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium',
                    'border-secondary-dark bg-white shadow-card ring-1 ring-secondary-dark dark:border-ink dark:bg-surface-2 dark:ring-ink' => $focus === $tab['key'],
                    'border-secondary-soft bg-white hover:border-secondary-light dark:border-line dark:bg-surface-1' => $focus !== $tab['key'],
                ])
            >
                <span @class(['text-2xl font-bold leading-none tabular-nums', 'text-status-critical' => $focusCounts[$tab['key']] > 0, 'text-secondary-medium dark:text-ink-muted' => $focusCounts[$tab['key']] === 0])>{{ $focusCounts[$tab['key']] }}</span>
                <span class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ $tab['label'] }}</span>
                @if ($focus === $tab['key'])
                    <x-ui.focus-clear-mark :label="__('report_templates.queue.focus_press_again')" data-test="focus-tab-clear-{{ $tab['key'] }}" />
                @endif
            </button>
        @endforeach
    </div>
@endif
