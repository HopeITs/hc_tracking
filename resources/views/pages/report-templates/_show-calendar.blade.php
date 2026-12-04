{{--
    The "Calendar" tab (redesigned with Rami's notes of 2026-12-04): a
    12-month grid of the year chosen, its rows grouped in three bands —
    Indicators (one row per line), Every report (monthly questions, the
    beneficiaries table and supporting files, monthly extra fields) and
    Quarter end (one row per proposal). Read only. Each mark has its own
    shape as well as its shade, so it reads without colour: a red dot is due,
    a red ring is waiting for confirmation, a red dot in a ring is a quarter
    end, a grey ring is a retired line's past month, a grey square a
    narrative question, a dark square the beneficiaries table and files, and
    a grey diamond a monthly extra field. The current month is outlined in
    red and months outside the reporting window are hatched. The legend
    below follows the same bands.
--}}
@php
    $grid = $this->calendarGrid;
    $markClasses = [
        'due' => 'size-3 rounded-full bg-primary',
        'quarter' => 'size-3 rounded-full bg-primary ring-2 ring-secondary-medium ring-offset-1 dark:ring-ink-muted dark:ring-offset-surface-1',
        'pending' => 'size-3 rounded-full border-2 border-primary',
        'retired' => 'size-3 rounded-full border-2 border-secondary-light dark:border-line-strong',
        'question' => 'size-2.5 rounded-[2px] bg-secondary-light dark:bg-line-strong',
        'table' => 'size-2.5 rounded-[2px] bg-secondary-dark dark:bg-ink',
        'field' => 'size-2.5 rotate-45 rounded-[1px] bg-secondary-medium dark:bg-ink-muted',
    ];
    $outsideCell = 'bg-[repeating-linear-gradient(135deg,transparent_0_5px,rgb(0_0_0/0.04)_5px_6px)] dark:bg-[repeating-linear-gradient(135deg,transparent_0_5px,rgb(255_255_255/0.05)_5px_6px)]';
@endphp

<section class="flex flex-col gap-4" data-test="template-calendar" aria-labelledby="template-tab-calendar">
    @if ($grid === null)
        <p class="rounded-xl border border-panel-border bg-white p-4 text-sm text-secondary-medium dark:bg-surface-1 dark:text-ink-muted">{{ __('report_templates.tabs.calendar_no_window') }}</p>
    @else
        @php
            $bands = [];
            $indicatorRows = [];
            foreach ($grid['lines'] as $line) {
                $indicatorRows[] = ['key' => 'line-'.$line['id'], 'attr' => 'data-cal-line="'.$line['id'].'"', 'label' => $line['name'], 'cells' => $line['cells'], 'muted' => $line['status'] === \App\Enums\ReportTemplateLineStatus::Retired];
            }
            $everyRows = [];
            if ($grid['monthly'] !== null) {
                $everyRows[] = ['key' => 'monthly', 'attr' => 'data-cal-monthly', 'label' => __('report_templates.tabs.calendar_monthly_questions'), 'cells' => $grid['monthly'], 'muted' => false];
            }
            $everyRows[] = ['key' => 'beneficiaries', 'attr' => 'data-cal-beneficiaries', 'label' => __('report_templates.settings.calendar_beneficiaries'), 'cells' => $grid['beneficiaries'], 'muted' => false];
            if ($grid['fields'] !== null) {
                $everyRows[] = ['key' => 'fields', 'attr' => 'data-cal-fields', 'label' => __('report_templates.settings.calendar_fields'), 'cells' => $grid['fields'], 'muted' => false];
            }
            $quarterRows = [];
            foreach ($grid['quarters'] as $quarter) {
                $quarterRows[] = ['key' => 'quarter-'.$quarter['proposal']->id, 'attr' => 'data-cal-quarter="'.$quarter['proposal']->id.'"', 'label' => $quarter['proposal']->name, 'cells' => $quarter['cells'], 'muted' => false];
            }
            if ($indicatorRows !== []) {
                $bands[] = ['key' => 'indicators', 'title' => __('report_templates.calendar_tab.band_indicators'), 'rows' => $indicatorRows];
            }
            $bands[] = ['key' => 'every', 'title' => __('report_templates.calendar_tab.band_every'), 'rows' => $everyRows];
            if ($quarterRows !== []) {
                $bands[] = ['key' => 'quarter', 'title' => __('report_templates.calendar_tab.band_quarter'), 'rows' => $quarterRows];
            }
            $legend = [
                ['title' => __('report_templates.calendar_tab.band_indicators'), 'marks' => ['due', 'pending', 'retired']],
                ['title' => __('report_templates.calendar_tab.band_every'), 'marks' => ['question', 'table', 'field']],
                ['title' => __('report_templates.calendar_tab.band_quarter'), 'marks' => ['quarter']],
            ];
        @endphp

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('report_templates.tabs.calendar_year') }}">
                <span class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.calendar_year') }}</span>
                @foreach ($grid['years'] as $year)
                    <button
                        type="button"
                        wire:click="setCalendarYear('{{ $year }}')"
                        wire:key="calendar-year-{{ $year }}"
                        aria-pressed="{{ $year === $grid['year'] ? 'true' : 'false' }}"
                        data-test="calendar-year-{{ $year }}"
                        @class([
                            'min-h-10 rounded-full border px-4 text-sm font-semibold tabular-nums focus-visible:outline-2 focus-visible:outline-primary',
                            'border-primary bg-primary text-white' => $year === $grid['year'],
                            'border-secondary-light bg-white text-secondary-dark hover:bg-secondary-soft dark:border-line-strong dark:bg-surface-2 dark:text-ink' => $year !== $grid['year'],
                        ])
                    >{{ $year }}</button>
                @endforeach
            </div>
            <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.calendar_tab.read_only') }}</p>
        </div>

        <div class="overflow-x-auto rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised">
            <table class="w-full min-w-[46rem] border-collapse text-sm">
                <colgroup>
                    <col class="w-64">
                    @foreach ($grid['months'] as $month)
                        <col>
                    @endforeach
                </colgroup>
                <thead>
                    <tr class="border-b border-panel-border">
                        <th class="sticky start-0 z-10 bg-white px-3 py-2.5 text-start text-xs font-semibold text-secondary-medium dark:bg-surface-1 dark:text-ink-muted"><span class="sr-only">{{ __('report_templates.tab.col_indicator') }}</span></th>
                        @foreach ($grid['months'] as $month)
                            <th
                                scope="col"
                                @class([
                                    'px-1 py-2.5 text-center text-xs font-semibold uppercase',
                                    'bg-primary text-white' => $month['current'],
                                    'text-secondary-medium dark:text-ink-muted' => ! $month['current'],
                                    $outsideCell => ! $month['inside'] && ! $month['current'],
                                ])
                                @if ($month['current']) data-cal-current @endif
                            >{{ $month['label'] }}</th>
                        @endforeach
                    </tr>
                </thead>

                @foreach ($bands as $band)
                    <tbody wire:key="calendar-band-{{ $band['key'] }}" data-cal-band="{{ $band['key'] }}">
                        <tr class="border-t border-panel-border bg-secondary-soft/50 dark:bg-surface-2">
                            <th scope="colgroup" colspan="{{ count($grid['months']) + 1 }}" class="sticky start-0 px-3 py-1.5 text-start text-xs font-bold uppercase tracking-wide text-secondary-dark dark:text-ink">{{ $band['title'] }}</th>
                        </tr>
                        @foreach ($band['rows'] as $row)
                            <tr class="border-t border-panel-border/70 hover:bg-secondary-soft/30 dark:border-line/60 dark:hover:bg-surface-2/50" wire:key="calendar-row-{{ $row['key'] }}" {!! $row['attr'] !!}>
                                <th scope="row" class="sticky start-0 z-10 w-64 bg-white px-3 py-2 text-start text-sm font-semibold dark:bg-surface-1 {{ $row['muted'] ? 'text-secondary-medium line-through decoration-secondary-light dark:text-ink-muted' : 'text-secondary-dark dark:text-ink' }}">
                                    <span class="line-clamp-2" dir="auto" title="{{ $row['label'] }}">{{ $row['label'] }}</span>
                                </th>
                                @foreach ($grid['months'] as $month)
                                    @php
                                        $mark = $row['cells'][$month['key']] ?? null;
                                    @endphp
                                    <td @class([
                                        'px-1 py-2 text-center',
                                        'bg-secondary-soft/60 dark:bg-surface-2' => $month['current'],
                                        $outsideCell => ! $month['inside'] && ! $month['current'],
                                    ])>
                                        @if ($mark !== null)
                                            <span class="inline-block {{ $markClasses[$mark] }}" data-cal-mark="{{ $mark }}" role="img" aria-label="{{ __('report_templates.tabs.legend_'.$mark) }}"></span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>

        <div class="flex flex-col gap-3 rounded-panel border border-panel-border bg-white p-4 shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="calendar-legend">
            <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.tabs.legend_title') }}</h3>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                @foreach ($legend as $group)
                    <div class="flex flex-col gap-2">
                        <p class="type-label text-secondary-medium dark:text-ink-muted">{{ $group['title'] }}</p>
                        <ul class="flex flex-col gap-2 text-sm text-secondary-dark dark:text-ink">
                            @foreach ($group['marks'] as $mark)
                                <li class="flex items-start gap-2.5"><span class="mt-1 inline-flex size-4 shrink-0 items-center justify-center" aria-hidden="true"><span class="inline-block {{ $markClasses[$mark] }}"></span></span><span>{{ __('report_templates.tabs.legend_'.$mark) }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
                <div class="flex flex-col gap-2">
                    <p class="type-label text-secondary-medium dark:text-ink-muted">{{ __('report_templates.calendar_tab.band_months') }}</p>
                    <ul class="flex flex-col gap-2 text-sm text-secondary-dark dark:text-ink">
                        <li class="flex items-start gap-2.5"><span class="mt-0.5 inline-block h-4 w-6 shrink-0 rounded bg-primary" aria-hidden="true"></span><span>{{ __('report_templates.tabs.legend_current') }}</span></li>
                        <li class="flex items-start gap-2.5"><span class="mt-0.5 inline-block h-4 w-6 shrink-0 rounded border border-panel-border {{ $outsideCell }}" aria-hidden="true"></span><span>{{ __('report_templates.calendar_tab.legend_outside') }}</span></li>
                    </ul>
                </div>
            </div>
        </div>
    @endif
</section>
