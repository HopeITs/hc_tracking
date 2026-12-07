{{--
    The "Details" fold: the facts that tell where this template lives and who
    is behind it. Expects $template and $templateItems. `wire:ignore.self`
    keeps the fold's open state across Livewire updates.
--}}
@php
    $facts = $this->templateFacts;
    $notSet = __('report_templates.show.not_set');
    $factRows = [
        ['key' => 'governorate', 'label' => __('report_templates.show.fact_governorate'), 'value' => $facts['governorate'] ?? $notSet],
        ['key' => 'program', 'label' => __('report_templates.show.fact_program'), 'value' => $facts['program'] ?? $notSet],
        ['key' => 'program-manager', 'label' => __('report_templates.show.fact_program_manager'), 'value' => $facts['programManager'] ?? $notSet],
        ['key' => 'location', 'label' => __('report_templates.show.fact_location'), 'value' => $facts['location'] ?? __('report_templates.index.no_center')],
        ['key' => 'fills', 'label' => __('report_templates.show.fact_fills'), 'value' => $facts['fillers'] === [] ? __('report_templates.show.nobody_yet') : implode(__('report_templates.tab.list_separator'), $facts['fillers'])],
        ['key' => 'meal-officer', 'label' => __('report_templates.show.fact_meal_officer'), 'value' => $facts['mealOfficer'] ?? __('monthly_reports.approval.no_officer'), 'alarm' => $facts['mealOfficer'] === null],
    ];
@endphp

<details id="details" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" wire:ignore.self data-section="details">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.show.details_title') }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border p-4">
        <dl class="grid gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-3" data-template-facts>
            @foreach ($factRows as $fact)
                <div class="min-w-0" data-fact="{{ $fact['key'] }}">
                    <dt class="type-label text-secondary-medium dark:text-ink-muted">{{ $fact['label'] }}</dt>
                    <dd @class(['mt-1 text-sm font-semibold break-words', 'text-status-critical' => $fact['alarm'] ?? false, 'text-secondary-dark dark:text-ink' => ! ($fact['alarm'] ?? false)]) dir="auto">{{ $fact['value'] }}</dd>
                </div>
            @endforeach
        </dl>

        @if ($templateItems['template']['proposals'] !== [])
            <p class="flex flex-wrap items-baseline gap-x-2 gap-y-1 text-sm text-secondary-medium dark:text-ink-muted" data-test="template-proposals">
                <span class="font-semibold">{{ __('report_templates.tab.proposals') }}</span>
                @foreach ($templateItems['template']['proposals'] as $proposal)
                    <span dir="auto">{{ $proposal['name'] }}</span>
                @endforeach
            </p>
        @endif
    </div>
</details>
