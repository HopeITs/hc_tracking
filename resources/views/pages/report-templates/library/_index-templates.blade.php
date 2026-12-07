{{--
    The "Templates" tab of the report templates library: a search box and a
    program filter over one grid of template cards, each opening its own page.
    Included by ⚡index.blade.php. There is no "New" button: a new template is
    made by duplicating one from its page.
--}}
@php
    $templates = $this->visibleTemplates;
    $muted = 'text-secondary-medium dark:text-ink-muted';
@endphp

@if ($this->programTemplates->isEmpty())
    <x-ui.empty-state icon="document-text" :heading="__('program_templates.library.empty_heading')" :body="$this->canManage ? __('program_templates.library.empty_body') : __('program_templates.library.empty_viewer')" data-test="library-empty" />
@else
    <div class="dk-reg-bar" data-test="library-bar">
        <x-desk.register-search :label="__('program_templates.library.search')" :placeholder="__('program_templates.library.search')" wire:model.live.debounce.300ms="templateSearch" data-test="library-search" />

        @if (count($this->programOptions) > 1 || $program !== '')
            <x-ui.header-filter-select :label="__('program_templates.library.program_filter')" wire:model.live="program" :value="$program">
                <option value="">{{ __('program_templates.library.all_programs') }}</option>
                @foreach ($this->programOptions as $programId => $programName)
                    <option value="{{ $programId }}">{{ $programName }}</option>
                @endforeach
            </x-ui.header-filter-select>
        @endif

        <span class="type-meta ms-auto tabular-nums {{ $muted }}" data-test="library-count">{{ trans_choice('program_templates.library.templates_count', $templates->count()) }}</span>
    </div>

    @if ($templates->isEmpty())
        <p class="text-sm {{ $muted }}" data-test="library-no-match">{{ __('program_templates.library.no_match') }}</p>
    @else
        <div class="grid grid-cols-[repeat(auto-fill,minmax(min(100%,18rem),1fr))] gap-3.5" data-test="library-templates">
            @foreach ($templates as $template)
                <a
                    href="{{ route('report-templates.library.show', $template) }}"
                    wire:navigate
                    wire:key="library-template-{{ $template->id }}"
                    aria-label="{{ __('program_templates.library.open', ['name' => $template->name]) }}"
                    class="group flex flex-col gap-1.5 rounded-2xl border border-panel-border bg-white px-[18px] pt-4 pb-3 shadow-card transition hover:-translate-y-px hover:border-secondary-light focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary motion-reduce:transition-none dark:border-line dark:bg-surface-1 dark:hover:border-line-strong"
                    data-test="library-template-card"
                    data-library-program="{{ $template->program_id }}"
                >
                    <span class="text-xs font-semibold {{ $muted }}" dir="auto">{{ $template->program?->name }}</span>
                    <span class="text-base leading-snug font-bold break-words text-secondary-dark dark:text-ink" dir="auto">{{ $template->name }}</span>
                    <span class="text-[13px] text-secondary-dark/80 dark:text-ink-muted">
                        {{ trans_choice('program_templates.library.indicators_count', $template->indicators_count) }}
                        &middot; {{ trans_choice('program_templates.library.questions_count', $template->questions_count) }}
                    </span>
                    @if ($template->has_unapplied_changes)
                        <span class="inline-flex items-center gap-1.5 text-[13px] font-semibold text-status-critical" data-test="library-unapplied-badge">
                            <span aria-hidden="true" class="size-1.5 rounded-full bg-primary"></span>{{ __('program_templates.library.unapplied') }}
                        </span>
                    @endif
                    <span class="mt-auto flex items-center justify-between gap-2 border-t border-panel-border pt-2.5 text-[13px] {{ $muted }} dark:border-line">
                        <span>{{ trans_choice('program_templates.library.running_count', $template->report_templates_count) }}</span>
                        <flux:icon.chevron-right variant="micro" class="size-4 rtl:rotate-180" aria-hidden="true" />
                    </span>
                </a>
            @endforeach
        </div>
    @endif
@endif
