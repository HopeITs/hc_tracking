{{--
    The tabs over the template cards, for the MEAL Manager (user, 2026-12-04:
    tabs instead of the next-step card and big buttons). All, then each kind
    of work with its count, red while something waits. Pressing the open tab
    again goes back to All. Others see no tabs: they only read. Expects
    $focusCounts and $focus from the page.
--}}
@php
    $tabs = [
        ['key' => '', 'label' => __('report_templates.index.tab_all'), 'count' => $focusCounts['total'], 'alarm' => false],
        ['key' => 'placement', 'label' => __('report_templates.index.stat_placement'), 'count' => $focusCounts['placement'], 'alarm' => true],
        ['key' => 'pending', 'label' => __('report_templates.index.stat_pending'), 'count' => $focusCounts['pending'], 'alarm' => true],
        ['key' => 'lines', 'label' => __('report_templates.index.stat_lines'), 'count' => $focusCounts['lines'], 'alarm' => true],
        ['key' => 'changes', 'label' => __('report_templates.index.stat_changes'), 'count' => $focusCounts['changes'], 'alarm' => true],
    ];
@endphp

@if ($this->canBuild)
    <div class="mb-4 flex gap-1 overflow-x-auto border-b border-secondary-soft [scrollbar-width:none] dark:border-line" role="group" aria-label="{{ __('report_templates.index.tabs_label') }}" data-test="queue-focus-tabs">
        @foreach ($tabs as $tab)
            @php
                $isOpen = $focus === $tab['key'];
            @endphp
            <button
                type="button"
                wire:click="setFocus('{{ $tab['key'] }}')"
                wire:key="queue-tab-{{ $tab['key'] === '' ? 'all' : $tab['key'] }}"
                aria-pressed="{{ $isOpen ? 'true' : 'false' }}"
                data-test="queue-tab-{{ $tab['key'] === '' ? 'all' : $tab['key'] }}"
                @class([
                    '-mb-px flex shrink-0 cursor-pointer items-center gap-2 border-b-2 px-3 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-secondary-medium',
                    'border-primary text-secondary-dark dark:text-ink' => $isOpen,
                    'border-transparent text-secondary-medium hover:text-secondary-dark dark:text-ink-muted dark:hover:text-ink' => ! $isOpen,
                ])
            >
                {{ $tab['label'] }}
                <span @class([
                    'inline-flex min-w-6 items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-bold tabular-nums',
                    'bg-primary text-white' => $tab['alarm'] && $tab['count'] > 0,
                    'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink' => ! ($tab['alarm'] && $tab['count'] > 0),
                ])>{{ $tab['count'] }}</span>
            </button>
        @endforeach
    </div>
@endif
