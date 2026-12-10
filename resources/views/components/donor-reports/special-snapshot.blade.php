@props([
    'snapshot',
    'showFinance' => false,
    'print' => false,
    // Shown on the cover while building, before anything is saved.
    'title' => null,
    'audience' => null,
    'dueOn' => null,
])

{{--
    A custom donor report (snapshot schema_version 2, 2026-12-09), laid out to
    be read and tracked: a quiet cover, then one card per proposal with a
    summary line of tiles, then clearly separated sections - indicator cards
    (this period, to date, target, a progress bar, by center on demand),
    narratives grouped by question, supporting files, money. Only what was
    reported in the months; no warnings, no facts box, no red rule lines
    (owner, 2026-12-09). The live builder, the saved page and print share it.
    Money renders only when the snapshot carries it AND $showFinance.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $ink = 'text-secondary-dark dark:text-ink';
    $locale = app()->getLocale();
    $period = $snapshot['period'] ?? [];
    $blocks = $snapshot['proposals'] ?? [];
    $date = fn (?string $value): string => $value === null ? '' : \Carbon\CarbonImmutable::parse($value)->translatedFormat('M Y');
    $monthLabel = fn (string $ym): string => \Carbon\CarbonImmutable::createFromFormat('!Y-m', substr($ym, 0, 7))->translatedFormat('M Y');
    $periodLabel = $date($period['start'] ?? null) === $date($period['end'] ?? null) ? $date($period['start'] ?? null) : $date($period['start'] ?? null).' – '.$date($period['end'] ?? null);
    $donorName = $blocks[0]['header']['donor_name'] ?? null;
    $programPrefix = filled($snapshot['program']['name'] ?? null) ? $snapshot['program']['name'].' · ' : null;
    // A snapshot frozen before 2026-12-10 names a centre's row under `project_id`.
    $locationOf = fn (array $item): int => (int) ($item['location_id'] ?? $item['project_id'] ?? 0);
    $placeName = fn (string $name): string => $programPrefix !== null && str_starts_with($name, $programPrefix) ? substr($name, strlen($programPrefix)) : $name;
    $number = function (mixed $value): string {
        if ($value === null) {
            return '—';
        }

        $value = (float) $value;

        return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 1);
    };
    $figure = fn (?array $figure, string $measure): string => $figure === null || $figure['value'] === null ? '—' : ($measure === 'percentage' ? number_format((float) $figure['value'], 1).'%' : $number($figure['value']));
    $money = fn (float|int|string $amount): string => number_format((float) $amount, 2);
    $meta = array_filter([
        [__('donor_reports.donor'), $donorName],
        [__('donor_reports.special.step_program'), $snapshot['program']['name'] ?? null],
        [__('donor_reports.special.step_months'), $periodLabel],
        $audience === null ? null : [__('donor_reports.special.for_whom'), __('donor_reports.special.audience.'.$audience)],
        filled($dueOn) ? [__('funding_agreements.due'), \Carbon\CarbonImmutable::parse($dueOn)->translatedFormat(__('formats.date'))] : null,
    ], fn (?array $item): bool => $item !== null && filled($item[1]));
    $canLinkFiles = ! $print && \Illuminate\Support\Facades\Route::has('monthly-reports.files.download');
    $sectionClass = 'overflow-hidden rounded-xl border border-panel-border dark:border-line break-inside-avoid-page';
    $sectionHead = 'flex items-center gap-2 border-b border-panel-border bg-secondary-soft/30 px-4 py-2.5 dark:border-line dark:bg-surface-2';
    $countPill = 'ms-auto rounded-full bg-primary px-2 py-0.5 text-xs font-bold tabular-nums text-white';
    $red = 'text-status-critical';
@endphp

<div {{ $attributes->class('grid min-w-0 grid-cols-1 gap-5') }} data-special-snapshot>
    {{-- Cover --}}
    <section class="rounded-panel border border-panel-border bg-white p-5 sm:p-6 dark:border-line dark:bg-surface-1 dark:shadow-raised" data-special-cover>
        <p class="text-xs font-bold uppercase tracking-wide {{ $red }}">{{ __('donor_reports.special.kind') }}</p>
        @if (filled($title))
            <h2 class="mt-1 text-xl font-bold text-balance sm:text-2xl {{ $ink }}" dir="auto">{{ $title }}</h2>
        @endif
        <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:flex sm:flex-wrap sm:gap-x-10">
            @foreach ($meta as [$label, $value])
                <div class="min-w-0">
                    <dt class="text-xs {{ $muted }}">{{ $label }}</dt>
                    <dd class="font-semibold tabular-nums {{ $ink }}" dir="auto">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    @foreach ($blocks as $block)
        @php
            $blockHeader = $block['header'] ?? [];
            $pid = $blockHeader['proposal_id'] ?? $loop->index;
            $prefix = 'snapshot-'.$pid;
            $centerNames = collect($block['centers'] ?? [])->mapWithKeys(fn (array $center): array => [$locationOf($center) => $placeName((string) $center['name'])]);
            $indicatorRows = [...($block['indicators'] ?? []), ...array_map(fn (array $row): array => [...$row, 'historical' => true], $block['historical'] ?? [])];
            $narratives = collect($block['narratives'] ?? []);
            $files = $block['files'] ?? [];
            $finance = $showFinance && array_key_exists('finance', $block) ? $block['finance'] : null;
            $activities = $block['activities'] ?? [];
            $hasContent = $indicatorRows !== [] || $narratives->isNotEmpty() || $files !== [] || ($finance ?? []) !== [] || $activities !== [];
            $tiles = array_filter([
                array_key_exists('indicators', $block) ? [__('donor_reports.special.parts.indicators'), count($indicatorRows)] : null,
                array_key_exists('narratives', $block) ? [__('donor_reports.special.tiles.answers'), $narratives->count()] : null,
                array_key_exists('files', $block) ? [__('donor_reports.special.parts.files'), count($files)] : null,
                ...array_map(fn (array $line): array => [__('donor_reports.received'), $money($line['received']).' '.$line['currency']], $finance ?? []),
            ]);
        @endphp
        <article class="grid min-w-0 grid-cols-1 gap-5 rounded-panel border border-panel-border bg-white p-5 sm:p-6 dark:border-line dark:bg-surface-1 dark:shadow-raised" data-special-block="{{ $pid }}">
            {{-- Proposal header --}}
            <header class="flex min-w-0 flex-col gap-2">
                <h2 class="text-lg font-bold leading-snug sm:text-xl {{ $ink }}" dir="auto">{{ $blockHeader['proposal_name'] ?? '' }}</h2>
                <div class="flex flex-wrap items-center gap-1.5 text-xs">
                    @if (filled($blockHeader['contract_number'] ?? null))
                        <span class="inline-flex items-center gap-1 rounded-full border border-panel-border px-2.5 py-0.5 dark:border-line {{ $muted }}">
                            {{ __('donor_reports.contract_number') }} <span class="font-semibold {{ $ink }}"><x-ui.project-number :number="$blockHeader['contract_number']" /></span>
                        </span>
                    @endif
                    @foreach ($centerNames as $centerName)
                        <span class="inline-flex items-center gap-1 rounded-full bg-secondary-soft/50 px-2.5 py-0.5 dark:bg-surface-2 {{ $ink }}" dir="auto">
                            <flux:icon.map-pin variant="micro" class="size-3 {{ $red }}" />{{ $centerName }}
                        </span>
                    @endforeach
                </div>
            </header>

            @if (($block['outside_grant'] ?? false) === true)
                <p class="rounded-xl bg-secondary-soft/30 px-4 py-3 text-sm dark:bg-surface-2 {{ $muted }}" data-special-outside-grant>{{ __('donor_reports.special.outside_grant', ['period' => $periodLabel]) }}</p>
            @elseif (($block['centers_chosen'] ?? 1) === 0)
                <p class="rounded-xl bg-secondary-soft/30 px-4 py-3 text-sm dark:bg-surface-2 {{ $muted }}" data-special-no-centers>{{ __('donor_reports.special.no_centers_block') }}</p>
            @elseif (! $hasContent)
                <p class="rounded-xl bg-secondary-soft/30 px-4 py-3 text-sm dark:bg-surface-2 {{ $muted }}" data-special-nothing>{{ __('donor_reports.special.nothing_reported') }}</p>
            @else
                {{-- Summary tiles: what this proposal reported, at a glance. --}}
                @if ($tiles !== [])
                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4" data-special-tiles>
                        @foreach ($tiles as [$label, $value])
                            <div class="rounded-xl bg-secondary-soft/30 px-3 py-2.5 dark:bg-surface-2">
                                <dd class="text-lg font-bold leading-tight tabular-nums {{ $red }}">{{ $value }}</dd>
                                <dt class="text-xs {{ $muted }}">{{ $label }}</dt>
                            </div>
                        @endforeach
                    </dl>
                @endif

                {{-- Indicators: one card each, the figure first, then how far it is from its target. --}}
                @if ($indicatorRows !== [])
                    <section class="{{ $sectionClass }}" aria-labelledby="{{ $prefix }}-indicators" data-snapshot-indicators>
                        <h3 id="{{ $prefix }}-indicators" class="{{ $sectionHead }} text-sm font-bold {{ $ink }}">
                            <flux:icon.chart-bar variant="mini" class="size-4 {{ $red }}" />{{ __('donor_reports.sections.indicators') }}
                            <span class="{{ $countPill }}">{{ count($indicatorRows) }}</span>
                        </h3>
                        <div class="grid grid-cols-1 gap-3 p-3 sm:p-4 xl:grid-cols-2">
                            @foreach ($indicatorRows as $row)
                                @php
                                    $achievement = $row['is_tracking_only'] ? null : $row['achievement'];
                                    $bar = $achievement === null ? null : max(0, min(100, (float) $achievement));
                                @endphp
                                <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-panel-border p-4 dark:border-line" data-indicator-row="{{ $row['indicator_id'] }}">
                                    <div class="min-w-0">
                                        <p class="flex flex-wrap items-center gap-1.5 text-xs {{ $muted }}">
                                            <span class="tabular-nums" dir="ltr">{{ $row['code'] }}</span>
                                            @if ($row['is_cumulative'])
                                                <span class="rounded-full bg-secondary-soft/60 px-2 py-px dark:bg-surface-2">{{ __('donor_reports.cumulative') }}</span>
                                            @endif
                                            @if ($row['is_tracking_only'])
                                                <span class="rounded-full bg-secondary-soft/60 px-2 py-px dark:bg-surface-2">{{ __('donor_reports.tracking_only') }}</span>
                                            @endif
                                            @if ($row['historical'] ?? false)
                                                <span class="rounded-full bg-secondary-soft/60 px-2 py-px dark:bg-surface-2">{{ __('donor_reports.sections.historical') }}</span>
                                            @endif
                                        </p>
                                        <p class="mt-0.5 font-semibold leading-snug {{ $ink }}" dir="auto">{{ $row['name'] }}</p>
                                    </div>
                                    <dl class="grid grid-cols-3 gap-2 text-center">
                                        <div class="rounded-lg bg-secondary-soft/30 px-2 py-2 dark:bg-surface-2">
                                            <dd class="text-xl font-bold leading-tight tabular-nums {{ $red }}" dir="ltr" data-period-value>{{ $figure($row['period'], $row['measure']) }}</dd>
                                            <dt class="text-xs {{ $muted }}">{{ __('donor_reports.special.this_period') }}</dt>
                                            @if ($row['period']['denominator'] !== null)
                                                <dd class="text-xs tabular-nums {{ $muted }}" dir="ltr">{{ $number($row['period']['numerator']) }} / {{ $number($row['period']['denominator']) }}</dd>
                                            @endif
                                        </div>
                                        <div class="rounded-lg px-2 py-2">
                                            <dd class="text-xl font-bold leading-tight tabular-nums {{ $ink }}" dir="ltr" data-cumulative-value>{{ $figure($row['cumulative'], $row['measure']) }}</dd>
                                            <dt class="text-xs {{ $muted }}">{{ __('donor_reports.to_date') }}</dt>
                                        </div>
                                        <div class="rounded-lg px-2 py-2">
                                            <dd class="text-xl font-bold leading-tight tabular-nums {{ $ink }}" dir="ltr">{{ $row['measure'] === 'percentage' ? ($row['target'] === null ? '—' : number_format((float) $row['target'], 1).'%') : $number($row['target']) }}</dd>
                                            <dt class="text-xs {{ $muted }}">{{ __('donor_reports.target') }}</dt>
                                        </div>
                                    </dl>
                                    @if ($bar !== null)
                                        <div class="flex items-center gap-3">
                                            <div class="h-2 flex-1 rounded-full bg-secondary-soft dark:bg-surface-3" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($bar) }}" aria-label="{{ __('donor_reports.achievement') }}">
                                                <div class="h-2 rounded-full bg-primary dark:bg-brand" style="width: {{ round($bar, 1) }}%"></div>
                                            </div>
                                            <span class="shrink-0 text-sm font-bold tabular-nums {{ $red }}">{{ __('donor_reports.special.of_target', ['percent' => number_format((float) $achievement, 0)]) }}</span>
                                        </div>
                                    @endif
                                    @if (count($row['centers']) > 1)
                                        <details class="group rounded-lg border border-panel-border text-sm dark:border-line" @if ($print) open @endif>
                                            <summary class="flex cursor-pointer list-none items-center gap-1.5 px-3 py-2 font-semibold {{ $muted }} [&::-webkit-details-marker]:hidden">
                                                <flux:icon.chevron-right variant="micro" class="size-4 transition group-open:rotate-90 rtl:-scale-x-100 rtl:group-open:-rotate-90" />{{ __('donor_reports.special.by_center') }}
                                            </summary>
                                            <ul class="divide-y divide-secondary-soft px-3 pb-2 dark:divide-line">
                                                @foreach ($row['centers'] as $center)
                                                    <li class="flex items-baseline justify-between gap-3 py-1.5" data-center-row="{{ $locationOf($center) }}">
                                                        <span class="min-w-0 truncate {{ $ink }}" dir="auto">{{ $centerNames[$locationOf($center)] ?? '#'.$locationOf($center) }}</span>
                                                        <span class="shrink-0 tabular-nums {{ $muted }}" dir="ltr">{{ $figure($center['period'], $row['measure']) }} · {{ $figure($center['cumulative'], $row['measure']) }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                {{-- Activities at the end of the months. --}}
                @if ($activities !== [])
                    <section class="{{ $sectionClass }}" aria-labelledby="{{ $prefix }}-activities" data-snapshot-activities>
                        <h3 id="{{ $prefix }}-activities" class="{{ $sectionHead }} text-sm font-bold {{ $ink }}">
                            <flux:icon.clipboard-document-check variant="mini" class="size-4 {{ $red }}" />{{ __('donor_reports.sections.activities') }}
                            <span class="{{ $countPill }}">{{ count($activities) }}</span>
                        </h3>
                        <ul class="divide-y divide-secondary-soft dark:divide-line">
                            @foreach ($activities as $activity)
                                <li class="flex flex-col gap-1.5 px-4 py-3" data-activity="{{ $activity['result_id'] }}">
                                    <p class="font-medium {{ $ink }}" dir="auto">{{ $activity['statement'] }}</p>
                                    <div class="flex flex-wrap gap-1.5 text-xs">
                                        @foreach ($activity['centers'] as $center)
                                            <span class="rounded-full bg-secondary-soft/50 px-2.5 py-0.5 dark:bg-surface-2 {{ $ink }}" dir="auto">{{ $centerNames[$locationOf($center)] ?? '' }}: <span class="font-semibold">{{ $center['status'] === null ? __('donor_reports.no_status') : \App\Enums\ActivityStatus::from($center['status'])->label() }}</span></span>
                                        @endforeach
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                {{--
                    Narratives, month by month: pick a month (the latest first) and read that month's answers as
                    cards, question on top, answer in full; "All months" lays every answer out by question to
                    follow one question across time. Print shows all months.
                --}}
                @if ($narratives->isNotEmpty())
                    @php
                        $byMonth = $narratives->groupBy('month')->sortKeys();
                        $narrativeMonths = $byMonth->keys()->values();
                        $severalCenters = $narratives->map($locationOf)->unique()->count() > 1;
                        $centerTag = fn (array $answer): string => $severalCenters ? ($centerNames[$locationOf($answer)] ?? '') : '';
                        $chip = 'shrink-0 rounded-full px-3 py-1 text-xs font-semibold tabular-nums transition';
                    @endphp
                    <section class="{{ $sectionClass }}" aria-labelledby="{{ $prefix }}-narratives" data-snapshot-narratives
                        x-data="{ month: @js($print ? 'all' : $narrativeMonths->last()) }">
                        <h3 id="{{ $prefix }}-narratives" class="{{ $sectionHead }} text-sm font-bold {{ $ink }}">
                            <flux:icon.chat-bubble-bottom-center-text variant="mini" class="size-4 {{ $red }}" />{{ __('donor_reports.sections.narratives') }}
                            <span class="{{ $countPill }}">{{ $narratives->count() }}</span>
                        </h3>

                        @unless ($print)
                            {{-- Month picker: the chosen month is solid red. --}}
                            <div class="flex items-center gap-1.5 overflow-x-auto border-b border-panel-border px-4 py-2.5 dark:border-line" role="tablist" aria-label="{{ __('donor_reports.special.step_months') }}" data-narrative-months>
                                @foreach ($narrativeMonths as $ym)
                                    <button type="button" role="tab" x-on:click="month = @js($ym)" x-bind:aria-selected="month === @js($ym)"
                                        x-bind:class="month === @js($ym) ? 'bg-primary text-white' : 'bg-secondary-soft/40 text-secondary-dark hover:bg-secondary-soft dark:bg-surface-2 dark:text-ink'"
                                        class="{{ $chip }}">{{ $monthLabel($ym) }}</button>
                                @endforeach
                                <span class="mx-1 h-4 w-px shrink-0 bg-secondary-soft dark:bg-line" aria-hidden="true"></span>
                                <button type="button" role="tab" x-on:click="month = 'all'" x-bind:aria-selected="month === 'all'"
                                    x-bind:class="month === 'all' ? 'bg-primary text-white' : 'border border-secondary-light text-secondary-dark hover:border-secondary-dark dark:border-line dark:text-ink'"
                                    class="{{ $chip }}" data-narrative-all>{{ __('donor_reports.special.all_months') }}</button>
                            </div>

                            {{-- One month: its answers as cards. --}}
                            @foreach ($byMonth as $ym => $answers)
                                <div class="grid gap-3 p-4 md:grid-cols-2" x-show="month === @js($ym)" @unless ($loop->last) x-cloak style="display: none" @endunless data-narrative-month="{{ $ym }}">
                                    @foreach ($answers as $answer)
                                        <article class="flex min-w-0 flex-col gap-2 rounded-xl bg-secondary-soft/30 p-4 dark:bg-surface-2">
                                            <header class="flex items-start gap-2">
                                                <flux:icon.chat-bubble-left-ellipsis variant="mini" class="mt-0.5 size-4 shrink-0 {{ $red }}" />
                                                <h4 class="text-sm font-semibold leading-snug {{ $muted }}" dir="auto">{{ $answer['question'] }}</h4>
                                            </header>
                                            <p class="whitespace-pre-line text-[15px] leading-relaxed {{ $ink }}" dir="auto">{{ filled($answer['answer']) ? $answer['answer'] : '—' }}</p>
                                            @if ($centerTag($answer) !== '')
                                                <span class="mt-auto inline-flex items-center gap-1 self-start rounded-full bg-white px-2 py-0.5 text-xs dark:bg-surface-1 {{ $muted }}" dir="auto"><flux:icon.map-pin variant="micro" class="size-3 {{ $red }}" />{{ $centerTag($answer) }}</span>
                                            @endif
                                        </article>
                                    @endforeach
                                </div>
                            @endforeach
                        @endunless

                        {{--
                            All months, compact: one row per month (and center), one column per question, each
                            answer cut to two lines until clicked. Print shows every answer in full.
                        --}}
                        @php
                            $questions = $narratives->pluck('question')->unique()->values();
                            $allRows = $narratives->groupBy(fn (array $answer): string => $answer['month'].'|'.$locationOf($answer))->sortKeys();
                        @endphp
                        <div class="overflow-x-auto" @unless ($print) x-show="month === 'all'" x-cloak style="display: none" @endunless data-narrative-all-view>
                            <table class="w-full border-collapse text-sm" style="min-width: {{ 9 + $questions->count() * 16 }}rem">
                                <thead>
                                    <tr class="border-b border-panel-border bg-surface-2 dark:border-line">
                                        <th scope="col" class="sticky start-0 z-10 w-36 bg-surface-2 px-4 py-2.5 text-start text-xs font-bold uppercase tracking-wide {{ $muted }}">{{ __('donor_reports.special.month_column') }}</th>
                                        @foreach ($questions as $question)
                                            <th scope="col" class="px-4 py-2.5 text-start align-bottom text-xs font-bold {{ $ink }}" dir="auto">
                                                <span class="flex items-start gap-1.5"><flux:icon.chat-bubble-left-ellipsis variant="micro" class="mt-px size-3.5 shrink-0 {{ $red }}" /><span class="line-clamp-2">{{ $question }}</span></span>
                                            </th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-secondary-soft dark:divide-line">
                                    @foreach ($allRows as $rowAnswers)
                                        @php
                                            $first = $rowAnswers->first();
                                            $byQuestion = $rowAnswers->keyBy('question');
                                        @endphp
                                        <tr class="align-top" data-narrative-row="{{ $first['month'] }}">
                                            <th scope="row" class="sticky start-0 z-10 bg-white px-4 py-3 text-start font-normal dark:bg-surface-1">
                                                <span class="block text-xs font-bold tabular-nums {{ $red }}">{{ $monthLabel($first['month']) }}</span>
                                                @if ($centerTag($first) !== '')
                                                    <span class="block text-xs {{ $muted }}" dir="auto">{{ $centerTag($first) }}</span>
                                                @endif
                                            </th>
                                            @foreach ($questions as $question)
                                                @php
                                                    $text = $byQuestion->get($question)['answer'] ?? null;
                                                @endphp
                                                <td class="px-4 py-3">
                                                    @if (filled($text))
                                                        @if ($print)
                                                            <p class="whitespace-pre-line {{ $ink }}" dir="auto">{{ $text }}</p>
                                                        @else
                                                            <button type="button" x-data="{ open: false }" x-on:click="open = ! open" x-bind:aria-expanded="open"
                                                                class="block w-full cursor-pointer text-start {{ $ink }}" dir="auto">
                                                                <span class="block whitespace-pre-line" x-bind:class="open ? '' : 'line-clamp-2'">{{ $text }}</span>
                                                            </button>
                                                        @endif
                                                    @else
                                                        <span class="{{ $muted }}">—</span>
                                                    @endif
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                @endif

                {{-- Supporting files --}}
                @if ($files !== [])
                    <section class="{{ $sectionClass }}" aria-labelledby="{{ $prefix }}-files" data-snapshot-files>
                        <h3 id="{{ $prefix }}-files" class="{{ $sectionHead }} text-sm font-bold {{ $ink }}">
                            <flux:icon.paper-clip variant="mini" class="size-4 {{ $red }}" />{{ __('donor_reports.special.parts.files') }}
                            <span class="{{ $countPill }}">{{ count($files) }}</span>
                        </h3>
                        <ul class="divide-y divide-secondary-soft dark:divide-line">
                            @foreach ($files as $file)
                                <li class="flex items-center gap-3 px-4 py-2.5" data-evidence-file="{{ $file['id'] }}">
                                    <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-secondary-soft/50 dark:bg-surface-2"><flux:icon.document-text variant="mini" class="size-4 {{ $red }}" /></span>
                                    <span class="min-w-0 flex-1">
                                        @if ($canLinkFiles)
                                            <a class="block truncate font-semibold underline-offset-2 hover:underline {{ $ink }}" href="{{ route('monthly-reports.files.download', [tap(new \App\Models\MonthlyReport, fn ($report) => $report->id = (int) $file['monthly_report_id']), $file['id']]) }}" dir="auto">{{ $file['name'] }}</a>
                                        @else
                                            <span class="block truncate font-semibold {{ $ink }}" dir="auto">{{ $file['name'] }}</span>
                                        @endif
                                        <span class="block text-xs {{ $muted }}" dir="auto">{{ $locale === 'ar' ? $file['evidence_type_ar'] : ($file['evidence_type_en'] ?? $file['evidence_type_ar']) }} · {{ $centerNames[$locationOf($file)] ?? '' }} · {{ $monthLabel($file['month']) }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                {{-- Money, for money holders only. --}}
                @if ($finance !== null)
                    <section class="{{ $sectionClass }}" aria-labelledby="{{ $prefix }}-finance" data-snapshot-finance>
                        <h3 id="{{ $prefix }}-finance" class="{{ $sectionHead }} text-sm font-bold {{ $ink }}">
                            <flux:icon.banknotes variant="mini" class="size-4 {{ $red }}" />{{ __('donor_reports.sections.finance') }}
                        </h3>
                        @if ($finance === [])
                            <p class="px-4 py-3 text-sm {{ $muted }}">{{ __('donor_reports.no_transfers_in_period') }}</p>
                        @else
                            <div class="grid gap-3 p-3 sm:p-4">
                                @foreach ($finance as $line)
                                    <dl class="grid grid-cols-3 gap-2 text-center" data-finance-currency="{{ $line['currency'] }}">
                                        <div class="rounded-lg bg-secondary-soft/30 px-2 py-2 dark:bg-surface-2">
                                            <dd class="text-lg font-bold tabular-nums {{ $red }}" dir="ltr">{{ $money($line['received']) }} <span class="text-xs font-semibold {{ $muted }}">{{ $line['currency'] }}</span></dd>
                                            <dt class="text-xs {{ $muted }}">{{ __('donor_reports.received') }}</dt>
                                        </div>
                                        <div class="rounded-lg px-2 py-2">
                                            <dd class="text-lg font-bold tabular-nums {{ $ink }}" dir="ltr">
                                                @forelse ($line['fees'] as $fee)
                                                    <span class="block">{{ $money($fee['amount']) }} <span class="text-xs font-semibold {{ $muted }}">{{ $fee['currency'] }}</span></span>
                                                @empty
                                                    —
                                                @endforelse
                                            </dd>
                                            <dt class="text-xs {{ $muted }}">{{ __('donor_reports.fees') }}</dt>
                                        </div>
                                        <div class="rounded-lg px-2 py-2">
                                            <dd class="text-lg font-bold tabular-nums {{ $ink }}" dir="ltr">{{ $money($line['net']) }} <span class="text-xs font-semibold {{ $muted }}">{{ $line['currency'] }}</span></dd>
                                            <dt class="text-xs {{ $muted }}">{{ __('donor_reports.net') }}</dt>
                                        </div>
                                    </dl>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endif
            @endif
        </article>
    @endforeach
</div>
