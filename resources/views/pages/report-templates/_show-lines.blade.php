{{--
    The "What the center reports" fold of the template page (redesigned with
    Rami's notes of 2026-12-04): the indicator lines grouped by proposal, each
    a card with its target, schedule, who enters it, its months and status,
    edit and retire for the MEAL Manager only; then the read-only activity
    calendar, compact enough to fit (a dot per scheduled month, the year above
    its months, the current month shaded). Ported from the project tab (no project lookups). Expects
    $template, $templateItems and $canManageTemplate; the confirm bar follows
    the fold so it stays in reach while the manager picks lines.
--}}
<details id="lines" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" wire:ignore.self data-section="lines" data-report-template>
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.show.lines_title') }}</span>
        <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $templateItems['template']['lineCount'] }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border pb-4">
            @if ($templateItems['notReportedTargets'] !== [])
                <div class="flex flex-col gap-1 p-4 text-sm" data-not-reported-targets>
                    <h3 class="font-semibold">{{ __('report_templates.placement_not_reported') }}</h3>
                    @foreach ($templateItems['notReportedTargets'] as $target)
                        <span dir="auto">{{ $target['name'] }}</span>
                    @endforeach
                </div>
            @endif

            @if ($templateItems['groups'] === [])
                <x-ui.empty-state icon="clipboard-document-list" :heading="__('report_templates.tab.empty_heading')" :body="__('report_templates.tab.empty_body')" />
            @else
                <div class="flex flex-col gap-5 p-3.5 lg:p-5">
                    @foreach ($templateItems['groups'] as $group)
                        <section class="flex flex-col gap-2" wire:key="template-group-{{ $group['key'] }}" aria-labelledby="template-group-{{ $group['key'] }}">
                            <h3 id="template-group-{{ $group['key'] }}" class="flex flex-wrap items-baseline gap-2 text-sm font-bold text-secondary-dark dark:text-ink">
                                <span dir="auto">{{ $group['title'] }}</span>
                                @if ($group['code'] !== null)
                                    <span class="type-meta font-semibold text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $group['code'] }}</span>
                                @endif
                            </h3>

                            @if ($group['lines'] !== [])
                                <ul class="grid gap-2.5 xl:grid-cols-2" aria-label="{{ $group['title'] }}">
                                    @foreach ($group['lines'] as $line)
                                        @php
                                            $isPending = $line['status'] === \App\Enums\ReportTemplateLineStatus::Pending;
                                            $isRetired = $line['status'] === \App\Enums\ReportTemplateLineStatus::Retired;
                                        @endphp
                                        <li wire:key="template-line-{{ $line['id'] }}" data-template-line="{{ $line['id'] }}" @class([
                                            'flex min-w-0 gap-3 rounded-xl border p-3.5',
                                            'border-primary' => $isPending,
                                            'border-panel-border dark:border-line' => ! $isPending,
                                            'opacity-70' => $isRetired,
                                        ])>
                                            @if ($canManageTemplate && $line['confirmable'])
                                                <input
                                                    type="checkbox"
                                                    value="{{ $line['id'] }}"
                                                    wire:model.live="selectedTemplateLineIds"
                                                    data-template-select="{{ $line['id'] }}"
                                                    aria-label="{{ __('report_templates.tab.select_line', ['name' => $line['name']]) }}"
                                                    class="mt-1 size-5 shrink-0 rounded border-secondary-light accent-primary focus-visible:outline-2 focus-visible:outline-primary dark:border-line-strong"
                                                />
                                            @endif

                                            <div class="flex min-w-0 flex-1 flex-col gap-2">
                                                <div class="flex items-start justify-between gap-3">
                                                    <div class="min-w-0">
                                                        <span class="block text-[15px] font-bold text-secondary-dark dark:text-ink" dir="auto">{{ $line['name'] }}</span>
                                                        @if ($line['code'] !== null)
                                                            <span class="type-meta block text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $line['code'] }}</span>
                                                        @endif
                                                    </div>
                                                    <div class="shrink-0 text-end">
                                                        <span class="block text-xl leading-none font-bold tabular-nums text-secondary-dark dark:text-ink" dir="ltr">{{ $line['target'] ?? '—' }}</span>
                                                        <span class="type-label text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tab.col_target') }}</span>
                                                    </div>
                                                </div>

                                                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                                                    <span @class([
                                                        'inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 font-bold',
                                                        'bg-primary text-white' => $isPending,
                                                        'bg-secondary-dark text-white dark:bg-ink dark:text-surface-0' => $line['status'] === \App\Enums\ReportTemplateLineStatus::Confirmed,
                                                        'border border-secondary-light text-secondary-medium dark:border-line-strong dark:text-ink-muted' => $isRetired,
                                                    ]) data-line-status="{{ $line['status']->value }}">{{ $line['status']->label() }}</span>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" title="{{ __('report_templates.tab.col_schedule') }}">
                                                        <flux:icon name="arrow-path" variant="micro" class="size-3 shrink-0" aria-hidden="true" /><span class="sr-only">{{ __('report_templates.tab.col_schedule') }}:</span>{{ $line['scheduleLabel'] }}
                                                    </span>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" title="{{ __('report_templates.tab.col_entered_by') }}">
                                                        <flux:icon name="user" variant="micro" class="size-3 shrink-0" aria-hidden="true" /><span class="sr-only">{{ __('report_templates.tab.col_entered_by') }}:</span>{{ $line['enteredBy']->label() }}
                                                    </span>
                                                    <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-secondary-soft px-2 py-0.5 font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" title="{{ __('report_templates.tab.col_window') }}">
                                                        <flux:icon name="calendar" variant="micro" class="size-3 shrink-0" aria-hidden="true" /><span class="sr-only">{{ __('report_templates.tab.col_window') }}:</span>{{ $line['window'] }}
                                                    </span>
                                                    @if ($line['denominatorBasis'] === \App\Enums\DenominatorBasis::Fixed && $line['fixedDenominator'] !== null)
                                                        <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-secondary-soft px-2 py-0.5 font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" title="{{ __('report_templates.tab.denominator') }}" data-template-denominator="{{ $line['id'] }}">
                                                            <flux:icon name="divide" variant="micro" class="size-3 shrink-0" aria-hidden="true" /><span class="sr-only">{{ __('report_templates.tab.denominator') }}:</span>{{ __('report_templates.tab.denominator_fixed', ['count' => \Illuminate\Support\Number::format($line['fixedDenominator'])]) }}
                                                        </span>
                                                    @elseif ($line['denominatorBasis'] === \App\Enums\DenominatorBasis::Entered)
                                                        <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink" title="{{ __('report_templates.tab.denominator') }}" data-template-denominator="{{ $line['id'] }}">
                                                            <flux:icon name="divide" variant="micro" class="size-3 shrink-0" aria-hidden="true" /><span class="sr-only">{{ __('report_templates.tab.denominator') }}:</span><span dir="auto">{{ $line['denominatorLabel'] !== null && $line['denominatorLabel'] !== '' ? __('report_templates.tab.denominator_entered_named', ['label' => $line['denominatorLabel']]) : __('report_templates.tab.denominator_entered') }}</span>
                                                        </span>
                                                    @endif
                                                </div>

                                                @if ($line['unlinked'] || $line['needsMonths'] || $line['missingFixedDenominator'] || $line['missingDenominatorBasis'])
                                                    <span class="flex flex-wrap gap-1">
                                                        @if ($line['unlinked'])
                                                            <span class="inline-flex items-center gap-1 rounded-full border border-status-critical px-2 py-0.5 text-[11px] font-bold text-status-critical" data-template-flag="unlinked-{{ $line['id'] }}">
                                                                <flux:icon name="link-slash" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                                                {{ __('report_templates.link_library_first') }}
                                                            </span>
                                                        @endif
                                                        @if ($line['needsMonths'])
                                                            <span class="inline-flex items-center gap-1 rounded-full border border-status-critical px-2 py-0.5 text-[11px] font-bold text-status-critical" data-template-flag="months-{{ $line['id'] }}">
                                                                <flux:icon name="calendar" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                                                {{ __('report_templates.choose_measurement_months') }}
                                                            </span>
                                                        @endif
                                                        @if ($line['missingFixedDenominator'])
                                                            <span class="inline-flex items-center gap-1 rounded-full border border-status-critical px-2 py-0.5 text-[11px] font-bold text-status-critical" data-template-flag="denominator-{{ $line['id'] }}">
                                                                <flux:icon name="exclamation-circle" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                                                {{ __('report_templates.missing_fixed_denominator') }}
                                                            </span>
                                                        @endif
                                                        @if ($line['missingDenominatorBasis'])
                                                            <span class="inline-flex items-center gap-1 rounded-full border border-status-critical px-2 py-0.5 text-[11px] font-bold text-status-critical" data-template-flag="denominator-basis-{{ $line['id'] }}">
                                                                <flux:icon name="exclamation-circle" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                                                {{ __('report_templates.missing_denominator_basis') }}
                                                            </span>
                                                        @endif
                                                    </span>
                                                @endif
                                            </div>

                                            @if ($canManageTemplate && ! $isRetired)
                                                <div class="flex shrink-0 flex-col items-center gap-0.5">
                                                    <x-ui.button
                                                        tone="ghost"
                                                        size="sm"
                                                        icon="pencil-square"
                                                        wire:click="openTemplateLineModal({{ $line['id'] }})"
                                                        wire:target="openTemplateLineModal({{ $line['id'] }})"
                                                        wire:loading.attr="disabled"
                                                        :aria-label="__('report_templates.tab.edit_line', ['name' => $line['name']])"
                                                        data-test="template-edit-line-{{ $line['id'] }}"
                                                    />
                                                    @if ($line['status'] === \App\Enums\ReportTemplateLineStatus::Confirmed)
                                                        <x-ui.button
                                                            tone="ghost"
                                                            size="sm"
                                                            icon="stop-circle"
                                                            wire:click="askRetireTemplateLine({{ $line['id'] }})"
                                                            wire:target="askRetireTemplateLine({{ $line['id'] }})"
                                                            wire:loading.attr="disabled"
                                                            :aria-label="__('report_templates.tab.retire_line', ['name' => $line['name']])"
                                                            data-test="template-retire-line-{{ $line['id'] }}"
                                                        />
                                                    @endif
                                                </div>
                                            @elseif ($canManageTemplate)
                                                <div class="flex shrink-0 flex-col items-center gap-0.5">
                                                    <x-ui.button
                                                        tone="ghost"
                                                        size="sm"
                                                        icon="arrow-uturn-left"
                                                        wire:click="askBringBackTemplateLine({{ $line['id'] }})"
                                                        wire:target="askBringBackTemplateLine({{ $line['id'] }})"
                                                        wire:loading.attr="disabled"
                                                        :aria-label="__('report_templates.tab.bring_back_line', ['name' => $line['name']])"
                                                        data-test="template-bring-back-line-{{ $line['id'] }}"
                                                    />
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            @if ($group['unlinkedTargets'] !== [])
                                <div class="rounded-xl border border-dashed border-secondary-light p-3.5 dark:border-line-strong" data-template-unlinked-target>
                                    <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('report_templates.tab.unlinked_heading') }}</p>
                                    <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('report_templates.tab.unlinked_body') }}</p>
                                    <ul class="mt-2 flex flex-col gap-1.5">
                                        @foreach ($group['unlinkedTargets'] as $target)
                                            <li class="flex flex-wrap items-center gap-2 text-sm" wire:key="template-unlinked-{{ $target['id'] }}">
                                                <span dir="auto">{{ $target['name'] }}</span>
                                                @if ($target['code'] !== null)
                                                    <span class="type-meta text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $target['code'] }}</span>
                                                @endif
                                                <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-bold text-status-critical dark:bg-surface-2">
                                                    <flux:icon name="link-slash" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                                    {{ __('report_templates.link_library_first') }}
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </section>
                    @endforeach
                </div>
            @endif
    </div>

    @php
        $calendar = $this->templateCalendar;
        $calendarHasActivities = collect($calendar['groups'])->contains(fn (array $group): bool => $group['rows'] !== []);
        $calendarEditUrl = collect($calendar['groups'])->pluck('editUrl')->filter()->first();
        $calendarScope = $template->city_wide ? 'adjusted_field' : 'adjusted_center';
    @endphp

        <section class="mx-3.5 mb-4 flex flex-col gap-3 rounded-xl border border-panel-border p-3.5 lg:mx-5 dark:border-line" aria-labelledby="template-activity-calendar-title" data-activity-calendar>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h3 id="template-activity-calendar-title" class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.calendar.title') }}</h3>
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.calendar.subtitle') }}</p>
                </div>
                @if ($calendarEditUrl !== null && ! $calendar['multiple'])
                    <a href="{{ $calendarEditUrl }}" class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-secondary-light px-3 py-1.5 text-sm font-semibold text-secondary-dark hover:bg-secondary-soft dark:border-line-strong dark:text-ink dark:hover:bg-white/[0.06]" data-calendar-edit-link>
                        <flux:icon name="pencil-square" variant="micro" class="size-4" aria-hidden="true" />{{ __('report_templates.calendar.edit_link') }}
                    </a>
                @endif
            </div>

            @if (! $calendarHasActivities)
                <p class="text-sm text-secondary-medium dark:text-ink-muted" data-calendar-empty>
                    {{ __('report_templates.calendar.empty') }}
                    @if ($calendarEditUrl !== null && $calendar['multiple'])
                        <a href="{{ $calendarEditUrl }}" class="font-semibold text-secondary-dark underline underline-offset-2 dark:text-ink" data-calendar-edit-link>{{ __('report_templates.calendar.edit_link') }}</a>
                    @endif
                </p>
            @else
                @php
                    $calendarYears = collect($calendar['months'])->groupBy(fn (array $month): string => substr($month['key'], 0, 4));
                    $currentMonthKey = now()->format('Y-m');
                @endphp
                <div class="relative max-w-full overflow-x-auto rounded-lg border border-panel-border dark:border-line" tabindex="0" role="region" aria-label="{{ __('report_templates.calendar.title') }}">
                    <table class="w-full border-collapse text-sm">
                        <caption class="sr-only">{{ __('report_templates.calendar.title') }}</caption>
                        <thead class="bg-board-head">
                            <tr>
                                <th scope="col" rowspan="2" class="type-label sticky start-0 z-10 w-56 min-w-44 border-e border-panel-border bg-board-head px-3 py-2 text-start align-bottom text-secondary-medium dark:border-line dark:text-ink-faint">{{ __('report_templates.calendar.col_activity') }}</th>
                                @foreach ($calendarYears as $year => $yearMonths)
                                    <th scope="colgroup" colspan="{{ count($yearMonths) }}" class="border-s border-panel-border px-2 pt-2 pb-0.5 text-start text-xs font-bold tabular-nums text-secondary-dark dark:border-line dark:text-ink" dir="ltr">{{ $year }}</th>
                                @endforeach
                            </tr>
                            <tr>
                                @foreach ($calendar['months'] as $month)
                                    @php
                                        $monthDate = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $month['key'].'-01');
                                    @endphp
                                    <th scope="col" @class([
                                        'min-w-10 px-1 pt-0.5 pb-2 text-center text-[11px] font-semibold uppercase',
                                        'border-s border-panel-border dark:border-line' => $monthDate->month === 1 || $loop->first,
                                        'text-primary dark:text-ink' => $month['key'] === $currentMonthKey,
                                        'text-secondary-medium dark:text-ink-faint' => $month['key'] !== $currentMonthKey,
                                    ]) title="{{ $month['label'] }}">{{ $monthDate->translatedFormat('M') }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-board-line">
                            @foreach ($calendar['groups'] as $group)
                                @if ($calendar['multiple'])
                                    <tr data-calendar-group="{{ $group['proposal']->id }}">
                                        <th scope="colgroup" colspan="{{ count($calendar['months']) + 1 }}" class="sticky start-0 bg-secondary-soft px-3 py-2 text-start text-sm font-bold text-secondary-dark dark:bg-surface-2 dark:text-ink">
                                            <span dir="auto">{{ $group['proposal']->name }}</span>
                                            @if ($group['editUrl'] !== null)
                                                <a href="{{ $group['editUrl'] }}" class="ms-3 text-xs font-semibold underline underline-offset-2" data-calendar-edit-link>{{ __('report_templates.calendar.edit_link') }}</a>
                                            @endif
                                        </th>
                                    </tr>
                                @endif
                                @foreach ($group['rows'] as $row)
                                    <tr wire:key="calendar-row-{{ $row['id'] }}" data-calendar-row="{{ $row['id'] }}" class="hover:bg-secondary-soft/40 dark:hover:bg-surface-2/60">
                                        <th scope="row" class="sticky start-0 z-10 w-56 min-w-44 border-e border-panel-border bg-white px-3 py-2 text-start font-semibold text-secondary-dark dark:border-line dark:bg-surface-1 dark:text-ink">
                                            <span class="line-clamp-2" dir="auto" title="{{ $row['statement'] }}">{{ $row['statement'] }}</span>
                                            @if ($row['adjusted'])
                                                <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-bold text-secondary-dark dark:bg-surface-2 dark:text-ink" data-calendar-adjusted="{{ $row['id'] }}">
                                                    <flux:icon name="adjustments-horizontal" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                                    {{ __('report_templates.calendar.'.$calendarScope) }}
                                                </span>
                                            @endif
                                        </th>
                                        @foreach ($calendar['months'] as $month)
                                            @php
                                                $cell = $row['cells'][$month['key']] ?? null;
                                            @endphp
                                            <td @class([
                                                'px-1 py-2 text-center',
                                                'border-s border-panel-border dark:border-line' => str_ends_with($month['key'], '-01') || $loop->first,
                                                'bg-secondary-soft/50 dark:bg-surface-2/60' => $month['key'] === $currentMonthKey,
                                            ])>
                                                @if ($cell !== null)
                                                    <span class="inline-flex flex-col items-center gap-0.5" data-calendar-cell="{{ $row['id'] }}-{{ $month['key'] }}">
                                                        <span class="block size-3 rounded-full bg-primary" aria-hidden="true"></span>
                                                        @if ($cell['weeks'] !== null)
                                                            <span class="text-[10px] leading-none tabular-nums text-secondary-medium dark:text-ink-muted" dir="ltr" aria-hidden="true">{{ \App\Support\ReportTemplateReader::weeksText($cell['weeks']) }}</span>
                                                        @endif
                                                        <span class="sr-only">{{ $cell['label'] }}</span>
                                                    </span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-secondary-medium dark:text-ink-muted">
                    <span class="inline-flex items-center gap-1.5"><span class="block size-3 rounded-full bg-primary" aria-hidden="true"></span>{{ __('report_templates.calendar.legend_runs') }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="tabular-nums" dir="ltr">{{ __('report_templates.calendar.legend_weeks_sample') }}</span>{{ __('report_templates.calendar.legend_weeks') }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="block size-3 rounded-sm bg-secondary-soft dark:bg-surface-2" aria-hidden="true"></span>{{ __('report_templates.calendar.legend_now') }}</span>
                </p>
            @endif
        </section>
</details>

@if ($canManageTemplate && $templateItems['template']['pendingCount'] > 0 && $this->templateConfirmBlockers !== [])
    {{-- Why a confirmation would be refused, before anyone clicks (ConfirmReportTemplate::blockingPlaces). --}}
    <div class="flex flex-col gap-1.5 rounded-xl border border-status-critical px-4 py-3 text-sm text-status-critical" role="status" data-test="template-confirm-blockers">
        <p class="font-bold">{{ __('report_templates.confirm_blocked.heading') }}</p>
        @foreach ($this->templateConfirmBlockers as $blocker)
            <p class="flex flex-wrap items-start gap-x-2 gap-y-1">
                <flux:icon.exclamation-triangle variant="micro" class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                <span class="min-w-0 flex-1" dir="auto">{{ $blocker['reason'] }}</span>
                @if ($blocker['awaitingEmployeeId'] !== null && $blocker['awaitingEmployeeId'] !== auth()->user()?->employee_id)
                    <button type="button" class="font-semibold underline underline-offset-4" wire:click="remindPlaceResponsible({{ $blocker['row']->id }})" wire:loading.attr="disabled" wire:target="remindPlaceResponsible" data-test="remind-place-responsible-{{ $blocker['row']->id }}">{{ __('report_templates.confirm_blocked.remind') }}</button>
                @endif
                @can('view', $blocker['proposal'])
                    <a href="{{ route('proposals.show', $blocker['proposal']) }}" wire:navigate class="font-semibold underline underline-offset-4">{{ __('report_templates.confirm_blocked.open_proposal') }}</a>
                @endcan
            </p>
        @endforeach
    </div>
@endif

@if ($canManageTemplate && $templateItems['template']['pendingCount'] > 0)
    <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-panel-border bg-white px-4 py-3 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="template-confirm-bar">
        <div class="flex flex-wrap items-center gap-3">
            <span class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.show.confirm_bar_label') }}</span>
            @if ($templateItems['template']['confirmableCount'] > 0)
                <x-ui.button tone="ghost" size="sm" icon="check-circle" wire:click="selectAllPendingTemplateLines" wire:target="selectAllPendingTemplateLines" wire:loading.attr="disabled" data-test="template-select-all">{{ __('report_templates.tab.select_all') }}</x-ui.button>
            @endif
            <span class="type-meta tabular-nums text-secondary-medium dark:text-ink-muted" aria-live="polite">{{ trans_choice('report_templates.tab.selected_count', $selectedCount, ['count' => $selectedCount]) }}</span>
        </div>
        <x-ui.button tone="primary" size="sm" icon="check" wire:click="askConfirmReportTemplate" wire:target="askConfirmReportTemplate" wire:loading.attr="disabled" :disabled="$selectedCount === 0" data-test="template-confirm-button">{{ __('report_templates.tab.confirm_selected') }}</x-ui.button>
    </div>
@endif
