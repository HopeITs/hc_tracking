{{--
    The "Calendar" tab: a 12-month grid of the year chosen, one row per line,
    one for the monthly questions, one for the beneficiaries table and
    supporting files, one for the monthly extra fields (when any) and one per
    proposal for its quarter-end questions and fields (when the template asks
    any). Read only. Marks: a solid red dot is asked, a red ring is not
    confirmed yet, a red dot in a grey ring is a proposal's quarter end, a grey
    ring is a retired line's past month, a light grey dot a narrative question,
    a dark grey dot the beneficiaries table and a mid grey dot a monthly extra
    field.
--}}
@php
    $grid = $this->calendarGrid;
    $markClasses = [
        'due' => 'bg-primary',
        'quarter' => 'bg-primary ring-2 ring-secondary-medium ring-offset-1 dark:ring-ink-muted dark:ring-offset-surface-1',
        'pending' => 'border-2 border-primary',
        'retired' => 'border-2 border-secondary-light dark:border-line-strong',
        'question' => 'bg-secondary-light dark:bg-line-strong',
        'table' => 'bg-secondary-dark dark:bg-ink',
        'field' => 'bg-secondary-medium dark:bg-ink-muted',
    ];
@endphp

<section class="flex flex-col gap-4" data-test="template-calendar" aria-labelledby="template-tab-calendar">
    @if ($grid === null)
        <p class="rounded-xl border border-panel-border bg-white p-4 text-sm text-secondary-medium dark:bg-surface-1 dark:text-ink-muted">{{ __('report_templates.tabs.calendar_no_window') }}</p>
    @else
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.calendar_year') }}</span>
            @foreach ($grid['years'] as $year)
                <button
                    type="button"
                    wire:click="setCalendarYear('{{ $year }}')"
                    wire:key="calendar-year-{{ $year }}"
                    aria-pressed="{{ $year === $grid['year'] ? 'true' : 'false' }}"
                    data-test="calendar-year-{{ $year }}"
                    @class([
                        'min-h-11 rounded-lg border px-3 text-sm font-semibold tabular-nums focus-visible:outline-2 focus-visible:outline-primary',
                        'border-primary bg-primary text-white' => $year === $grid['year'],
                        'border-secondary-light bg-white text-secondary-dark dark:border-line-strong dark:bg-surface-2 dark:text-ink' => $year !== $grid['year'],
                    ])
                >{{ $year }}</button>
            @endforeach
        </div>

        <div class="overflow-x-auto rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised">
            <table class="w-full min-w-[44rem] border-collapse text-sm">
                <thead>
                    <tr>
                        <th class="sticky start-0 bg-white px-3 py-2 text-start text-xs font-semibold text-secondary-medium dark:bg-surface-1 dark:text-ink-muted"><span class="sr-only">{{ __('report_templates.tab.col_indicator') }}</span></th>
                        @foreach ($grid['months'] as $month)
                            <th
                                scope="col"
                                class="px-1 py-2 text-center text-xs font-semibold text-secondary-medium dark:text-ink-muted {{ $month['current'] ? 'rounded-t-lg border-x-2 border-t-2 border-primary text-primary dark:text-brand-text' : '' }}"
                                @if ($month['current']) data-cal-current @endif
                            >{{ $month['label'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @php
                        $rows = [];
                        foreach ($grid['lines'] as $line) {
                            $rows[] = ['key' => 'line-'.$line['id'], 'attr' => 'data-cal-line="'.$line['id'].'"', 'label' => $line['name'], 'cells' => $line['cells'], 'muted' => $line['status'] === \App\Enums\ReportTemplateLineStatus::Retired];
                        }
                        if ($grid['monthly'] !== null) {
                            $rows[] = ['key' => 'monthly', 'attr' => 'data-cal-monthly', 'label' => __('report_templates.tabs.calendar_monthly_questions'), 'cells' => $grid['monthly'], 'muted' => false];
                        }
                        $rows[] = ['key' => 'beneficiaries', 'attr' => 'data-cal-beneficiaries', 'label' => __('report_templates.settings.calendar_beneficiaries'), 'cells' => $grid['beneficiaries'], 'muted' => false];
                        if ($grid['fields'] !== null) {
                            $rows[] = ['key' => 'fields', 'attr' => 'data-cal-fields', 'label' => __('report_templates.settings.calendar_fields'), 'cells' => $grid['fields'], 'muted' => false];
                        }
                        foreach ($grid['quarters'] as $quarter) {
                            $rows[] = ['key' => 'quarter-'.$quarter['proposal']->id, 'attr' => 'data-cal-quarter="'.$quarter['proposal']->id.'"', 'label' => __('report_templates.tabs.calendar_quarter_row', ['proposal' => $quarter['proposal']->name]), 'cells' => $quarter['cells'], 'muted' => false];
                        }
                    @endphp

                    @foreach ($rows as $row)
                        <tr class="border-t border-panel-border" wire:key="calendar-row-{{ $row['key'] }}" {!! $row['attr'] !!}>
                            <th scope="row" class="sticky start-0 max-w-56 bg-white px-3 py-2 text-start text-sm font-semibold dark:bg-surface-1 {{ $row['muted'] ? 'text-secondary-medium dark:text-ink-muted' : 'text-secondary-dark dark:text-ink' }}" dir="auto">{{ $row['label'] }}</th>
                            @foreach ($grid['months'] as $month)
                                @php
                                    $mark = $row['cells'][$month['key']] ?? null;
                                @endphp
                                <td class="px-1 py-2 text-center {{ $month['current'] ? 'border-x-2 border-primary' : '' }} {{ $month['inside'] ? '' : 'bg-secondary-soft/50 dark:bg-surface-2/50' }}">
                                    @if ($mark !== null)
                                        <span class="inline-block size-3 rounded-full {{ $markClasses[$mark] }}" data-cal-mark="{{ $mark }}" role="img" aria-label="{{ __('report_templates.tabs.legend_'.$mark) }}"></span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="flex flex-col gap-2 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="calendar-legend">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.legend_title') }}</h3>
            <ul class="flex flex-col gap-2 text-sm text-secondary-dark dark:text-ink">
                @foreach (['due', 'pending', 'question', 'table', 'field', 'quarter', 'retired'] as $mark)
                    <li class="flex items-start gap-2"><span class="mt-1 inline-block size-3 shrink-0 rounded-full {{ $markClasses[$mark] }}" aria-hidden="true"></span><span>{{ __('report_templates.tabs.legend_'.$mark) }}</span></li>
                @endforeach
                <li class="flex items-start gap-2"><span class="mt-0.5 inline-block h-4 w-4 shrink-0 rounded border-2 border-primary" aria-hidden="true"></span><span>{{ __('report_templates.tabs.legend_current') }}</span></li>
            </ul>
        </div>
    @endif
</section>
