{{--
    The builder's choices (2026-12-09): one step at a time. Only Program shows
    first; each next step appears once the one before is chosen, so the left
    side grows with the report on the right and never scrolls on its own.
    Red marks only what guides: step numbers, the chosen edge, the first and
    last month, Save.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $stepClass = 'flex flex-col gap-3 border-b border-panel-border p-4 last:border-b-0 dark:border-line';
    $number = fn (int $step): string => '<span class="grid size-6 shrink-0 place-items-center rounded-full bg-primary text-xs font-bold text-white">'.$step.'</span>';
    $chosenProgram = $this->programId === null ? null : $this->programs->firstWhere('id', $this->programId);
    $rows = $this->proposalRows;
    $needle = mb_strtolower(trim($search));
    $matching = $needle === '' ? $rows : $rows->filter(fn (array $row): bool => str_contains(mb_strtolower($row['proposal']->name.' '.$row['proposal']->internal_project_number.' '.$row['proposal']->donor?->name), $needle));
    // Ticked rows always stay in view; the rest are capped so a long list stays fast.
    $rowLimit = 50;
    $visibleRows = $matching->filter(fn (array $row): bool => in_array($row['proposal']->id, $this->proposalIds, true))
        ->concat($matching->reject(fn (array $row): bool => in_array($row['proposal']->id, $this->proposalIds, true))->take($rowLimit));
    $hiddenRowCount = max(0, $matching->count() - $visibleRows->count());
    $monthsReady = $this->proposalIds !== [] && $fromMonth !== '' && $this->window !== null;
    $counts = $this->partCounts;
    $snapshotBlocks = $this->preview['snapshot']['proposals'] ?? [];
    $span = function (string $from, string $to): string {
        $start = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $from);
        $end = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $to);

        return $from === $to ? $start->translatedFormat('M Y') : $start->translatedFormat('M Y').' – '.$end->translatedFormat('M Y');
    };
    $monthCount = $monthsReady ? \Carbon\CarbonImmutable::createFromFormat('!Y-m', $fromMonth)->diffInMonths(\Carbon\CarbonImmutable::createFromFormat('!Y-m', $toMonth)) + 1 : 0;
    $monthClasses = [
        'edge' => 'border-primary bg-primary font-semibold text-white',
        'between' => 'border-secondary-soft bg-secondary-soft font-semibold text-secondary-dark dark:border-line dark:bg-surface-3 dark:text-ink',
        'open' => 'border-panel-border bg-white font-semibold text-secondary-dark hover:border-secondary-dark dark:hover:border-line-strong dark:border-line dark:bg-surface-1 dark:text-ink',
        'outside' => 'cursor-not-allowed border-dashed border-secondary-soft bg-transparent text-secondary-light dark:border-line dark:text-ink-faint',
        'future' => 'cursor-not-allowed border-secondary-soft bg-secondary-soft/40 text-secondary-light dark:border-line dark:bg-surface-2 dark:text-ink-faint',
    ];
    // Programs that can be used first, then the rest, each group by name.
    $programs = $this->programs->sortBy(fn (array $program): int => $program['active'] > 0 ? 0 : 1, SORT_REGULAR)->values();
    $anyActive = $programs->contains(fn (array $program): bool => $program['active'] > 0);
@endphp

<aside class="flex min-w-0 flex-col rounded-panel border border-panel-border bg-white dark:border-line dark:bg-surface-1 dark:shadow-raised" aria-label="{{ __('donor_reports.special.kind') }}" data-builder-rail>
    {{-- 1. Program --}}
    <section class="{{ $stepClass }}" data-builder-step="program">
        <h2 class="flex items-center gap-2 text-base font-bold">{!! $number(1) !!}{{ __('donor_reports.special.step_program') }}</h2>
        @if ($chosenProgram !== null)
            <div class="flex items-center justify-between gap-3 rounded-xl border border-secondary-soft bg-secondary-soft/30 px-3 py-2.5 dark:border-line dark:bg-surface-2">
                <div class="min-w-0">
                    <p class="font-semibold" dir="auto">{{ $chosenProgram['name'] }}</p>
                    <p class="text-xs {{ $muted }}">{{ trans_choice('donor_reports.special.active_count', $chosenProgram['active'], ['count' => $chosenProgram['active']]) }}</p>
                </div>
                <x-ui.button size="sm" wire:click="changeProgram" data-test="change-program">{{ __('donor_reports.change') }}</x-ui.button>
            </div>
        @else
            <p class="text-sm {{ $muted }}">{{ $anyActive ? __('donor_reports.special.program_help') : __('donor_reports.special.no_program_active') }}</p>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                @foreach ($programs as $program)
                    <button type="button" wire:click="chooseProgram({{ $program['id'] }})" @disabled($program['active'] === 0)
                        class="flex min-h-14 flex-col items-start gap-0.5 rounded-xl border px-3 py-2 text-start transition {{ $program['active'] === 0 ? 'cursor-not-allowed border-dashed border-secondary-soft bg-secondary-soft/20 dark:border-line dark:bg-surface-2' : 'border-panel-border hover:border-secondary-light dark:border-line' }}"
                        data-test="program-card-{{ $program['id'] }}">
                        <span class="font-semibold leading-tight {{ $program['active'] === 0 ? 'text-secondary-light dark:text-ink-faint' : '' }}" dir="auto">{{ $program['name'] }}</span>
                        <span class="text-xs {{ $muted }}">{{ trans_choice('donor_reports.special.active_count', $program['active'], ['count' => $program['active']]) }}</span>
                    </button>
                @endforeach
            </div>
        @endif
    </section>

    {{-- 2. Proposals: only once a program is chosen. --}}
    @if ($chosenProgram !== null)
        <section class="{{ $stepClass }}" data-builder-step="proposals">
            <h2 class="flex items-center gap-2 text-base font-bold">
                {!! $number(2) !!}{{ __('donor_reports.special.step_proposals') }}
                @if ($this->proposalIds !== [])
                    <span class="ms-auto text-xs font-semibold {{ $muted }}">{{ __('donor_reports.special.chosen_count', ['count' => count($this->proposalIds)]) }}</span>
                @endif
            </h2>
            @if ($rows->isEmpty())
                <p class="rounded-xl border border-dashed border-secondary-soft p-3 text-center text-sm {{ $muted }} dark:border-line" data-no-eligible-proposals>{{ __('donor_reports.special.no_proposals') }}</p>
            @else
                <p class="text-sm {{ $muted }}">{{ __('donor_reports.special.proposals_help') }}</p>
                @if ($rows->count() > 5)
                    <flux:input wire:model.live.debounce.250ms="search" icon="magnifying-glass" type="search" size="sm" :placeholder="__('donor_reports.special.search', ['program' => $chosenProgram['name']])" :aria-label="__('donor_reports.special.search', ['program' => $chosenProgram['name']])" data-test="proposal-search" />
                @endif
                <div class="flex flex-col gap-1.5">
                    @forelse ($visibleRows as $row)
                        @php
                            $proposal = $row['proposal'];
                            $reason = $this->blockedReason($row);
                            $ticked = in_array($proposal->id, $this->proposalIds, true);
                        @endphp
                        <div class="flex flex-col gap-1">
                            <button type="button" wire:click="toggleProposal({{ $proposal->id }})" @disabled($reason !== null) role="checkbox" aria-checked="{{ $ticked ? 'true' : 'false' }}"
                                class="grid grid-cols-[auto_1fr] items-start gap-x-2.5 rounded-xl border px-3 py-2 text-start transition {{ $ticked ? 'border-secondary-light bg-secondary-soft/30 dark:border-line-strong dark:bg-surface-2' :($reason !== null ? 'cursor-not-allowed border-dashed border-secondary-soft bg-secondary-soft/20 dark:border-line dark:bg-surface-2' : 'border-panel-border hover:border-secondary-light dark:border-line') }}"
                                data-test="proposal-row-{{ $proposal->id }}">
                                <span class="mt-0.5 grid size-4.5 place-items-center rounded border {{ $ticked ? 'border-primary bg-primary text-white' : 'border-secondary-light bg-white dark:border-line-strong dark:bg-surface-1' }}" aria-hidden="true">
                                    @if ($ticked)
                                        <flux:icon.check variant="micro" class="size-3.5" />
                                    @endif
                                </span>
                                <span class="min-w-0">
                                    <span class="block font-semibold leading-tight {{ $reason !== null ? 'text-secondary-light dark:text-ink-faint' : '' }}" dir="auto">{{ $proposal->name }}</span>
                                    <span class="block text-xs {{ $muted }}"><span dir="auto">{{ $proposal->donor?->name }}</span> · <x-ui.project-number :number="$proposal->internal_project_number" /></span>
                                    @if (! $proposal->lacksGrantDates())
                                        <span class="block text-xs tabular-nums {{ $muted }}">{{ __('donor_reports.special.grant', ['period' => $span($proposal->actual_date_begin->format('Y-m'), $proposal->effectiveDateEnd()->format('Y-m'))]) }}</span>
                                    @endif
                                    @if ($reason !== null)
                                        <span class="block text-xs font-semibold text-status-critical" data-blocked-reason>{{ __('donor_reports.'.$reason) }}</span>
                                    @endif
                                </span>
                            </button>
                            @if ($reason === 'special.blocked.no_grant_dates')
                                {{-- Said where it can be fixed: the proposal's Set grant dates, or who can. --}}
                                <p class="ps-10 text-xs {{ $muted }}">
                                    @can('update', $proposal)
                                        <a href="{{ route('proposals.show', ['proposal' => $proposal, 'grant_dates' => 1]) }}" wire:navigate class="font-semibold underline underline-offset-2" data-set-grant-dates>{{ __('donor_reports.set_grant_dates_link') }}</a>
                                    @else
                                        {{ __('donor_reports.grant_dates_who') }}
                                    @endcan
                                </p>
                            @endif
                        </div>
                    @empty
                        <p class="rounded-xl border border-dashed border-secondary-soft p-3 text-center text-sm {{ $muted }} dark:border-line">{{ __('donor_reports.special.no_match') }}</p>
                    @endforelse
                </div>
                @if ($hiddenRowCount > 0)
                    <p class="text-xs {{ $muted }}" data-more-proposals>{{ trans_choice('donor_reports.special.more_rows', $hiddenRowCount, ['count' => $hiddenRowCount]) }}</p>
                @endif
            @endif
            {{-- Outside the list: a proposal dropped because it stopped being usable is named even when none is left. --}}
            <flux:error name="proposalIds" />
        </section>
    @endif

    {{-- 3. Months: once a proposal is ticked. --}}
    @if ($this->proposalIds !== [])
        <section class="{{ $stepClass }}" data-builder-step="months">
            <h2 class="flex items-center gap-2 text-base font-bold">{!! $number(3) !!}{{ __('donor_reports.special.step_months') }}</h2>
            @if ($this->window === null || $fromMonth === '' || $toMonth === '')
                <p class="rounded-lg bg-secondary-soft/40 px-3 py-2 text-sm dark:bg-surface-2">{{ __('donor_reports.special.no_finished_month') }}</p>
            @else
                <div class="flex items-baseline justify-between gap-3 rounded-xl border border-panel-border bg-secondary-soft/20 px-3 py-2.5 dark:border-line dark:bg-surface-2" data-month-range>
                    <span class="text-base font-bold tabular-nums">{{ $span($fromMonth, $toMonth) }}</span>
                    <span class="shrink-0 text-xs {{ $muted }}">{{ trans_choice('donor_reports.special.months_count', $monthCount, ['count' => $monthCount]) }}</span>
                </div>
                <div class="flex flex-wrap gap-1.5">
                    @foreach (['all', '3', '6', 'year'] as $key)
                        <button type="button" wire:click="quickRange('{{ $key }}')" aria-pressed="{{ $quick === $key ? 'true' : 'false' }}"
                            class="rounded-full border px-3 py-1 text-sm transition {{ $quick === $key ? 'border-secondary-dark bg-secondary-dark text-white dark:border-ink dark:bg-ink dark:text-surface-0' : 'border-secondary-light hover:border-secondary-dark dark:hover:border-line-strong dark:border-line' }}"
                            data-test="quick-{{ $key }}">{{ __('donor_reports.special.quick.'.$key) }}</button>
                    @endforeach
                </div>
                <p class="text-xs {{ $muted }}">{{ $anchorMonth !== '' ? __('donor_reports.special.months_pick_last') : __('donor_reports.special.months_pick_first') }}</p>
                @foreach ($this->monthGrid as $year)
                    <div class="flex flex-col gap-1">
                        <h3 class="text-xs font-bold {{ $muted }}">{{ $year['year'] }}</h3>
                        <div class="grid grid-cols-6 gap-1">
                            @foreach ($year['months'] as $month)
                                @php
                                    $locked = in_array($month['state'], ['outside', 'future'], true);
                                    $title = match ($month['state']) {
                                        'outside' => __('donor_reports.special.legend.outside'),
                                        'future' => __('donor_reports.special.legend.future'),
                                        default => $month['label'].' '.$year['year'],
                                    };
                                @endphp
                                <button type="button" wire:click="pickMonth('{{ $month['ym'] }}')" @disabled($locked) title="{{ $title }}" aria-label="{{ $month['label'] }} {{ $year['year'] }} ({{ $title }})"
                                    class="h-9 rounded-lg border text-xs transition {{ $monthClasses[$month['state']] }}" data-test="month-{{ $month['ym'] }}" data-month-state="{{ $month['state'] }}">{{ $month['label'] }}</button>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <ul class="flex flex-wrap gap-x-3 gap-y-1 text-xs {{ $muted }}">
                    <li class="inline-flex items-center gap-1.5"><span class="h-3 w-3.5 rounded-sm bg-primary"></span>{{ __('donor_reports.special.legend.edges') }}</li>
                    <li class="inline-flex items-center gap-1.5"><span class="h-3 w-3.5 rounded-sm bg-secondary-soft dark:bg-surface-3"></span>{{ __('donor_reports.special.legend.between') }}</li>
                    <li class="inline-flex items-center gap-1.5"><span class="h-3 w-3.5 rounded-sm border border-dashed border-secondary-light dark:border-line"></span>{{ __('donor_reports.special.legend.outside') }}</li>
                    <li class="inline-flex items-center gap-1.5"><span class="h-3 w-3.5 rounded-sm bg-secondary-soft/40 ring-1 ring-secondary-soft dark:bg-surface-2 dark:ring-line"></span>{{ __('donor_reports.special.legend.future') }}</li>
                </ul>
                <flux:error name="fromMonth" />
            @endif
        </section>
    @endif

    @if ($monthsReady)
        {{-- 4. What the report shows --}}
        <section class="{{ $stepClass }}" data-builder-step="parts">
            <h2 class="flex items-center gap-2 text-base font-bold">{!! $number(4) !!}{{ __('donor_reports.special.step_parts') }}</h2>
            <div class="flex flex-col">
                @foreach (\App\Support\SpecialDonorReports::PARTS as $part)
                    @continue($part === 'finance' && ! $this->canSeeMoney)
                    @php
                        $has = $counts[$part] ?? 0;
                        $on = $has > 0 && in_array($part, $parts, true);
                    @endphp
                    <button type="button" role="switch" aria-checked="{{ $on ? 'true' : 'false' }}" wire:click="togglePart('{{ $part }}')" @disabled($has === 0)
                        class="flex items-center justify-between gap-3 border-b border-panel-border py-2.5 text-start last:border-b-0 dark:border-line {{ $has === 0 ? 'cursor-not-allowed' : '' }}" data-test="part-{{ $part }}">
                        <span class="min-w-0">
                            <span class="block font-semibold {{ $has === 0 ? 'text-secondary-light dark:text-ink-faint' : '' }}">{{ __('donor_reports.special.parts.'.$part) }}</span>
                            <span class="block text-xs {{ $muted }}">{{ $has > 0 ? trans_choice('donor_reports.special.has.'.$part, $has, ['count' => $has]) : __('donor_reports.special.none.'.$part) }}</span>
                        </span>
                        <span class="relative h-[22px] w-10 shrink-0 rounded-full transition {{ $on ? 'bg-primary' : ($has === 0 ? 'bg-secondary-soft dark:bg-surface-2' : 'bg-secondary-light dark:bg-line-strong') }}" aria-hidden="true">
                            <span class="absolute top-0.5 size-[18px] rounded-full bg-white shadow-sm transition-all {{ $on ? 'start-[20px]' : 'start-0.5' }}"></span>
                        </span>
                    </button>
                @endforeach
            </div>

            @php
                $indicatorTotal = collect($snapshotBlocks)->sum(fn (array $block): int => count($block['indicator_choices'] ?? []));
                $indicatorHidden = collect($this->hiddenIndicators)->flatten()->count();
                $centerTotal = $this->chosen->sum(fn ($proposal): int => $this->programCenters($proposal)->count());
                $centerHidden = collect($this->hiddenCenters)->flatten()->count();
                $several = count($this->proposalIds) > 1;
            @endphp
            @if (in_array('indicators', $parts, true) && $indicatorTotal > 0)
                <div x-data="{ open: false }" class="rounded-xl border border-panel-border bg-secondary-soft/20 dark:border-line dark:bg-surface-2">
                    <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-start font-semibold" data-test="fold-indicators">
                        {{ __('donor_reports.special.which_indicators') }}
                        <span class="text-xs font-normal {{ $muted }}">{{ $indicatorHidden === 0 ? __('donor_reports.special.all_of', ['count' => $indicatorTotal]) : __('donor_reports.special.some_of', ['shown' => $indicatorTotal - $indicatorHidden, 'total' => $indicatorTotal]) }}</span>
                    </button>
                    <div x-show="open" x-cloak class="flex flex-col gap-1 px-3 pb-3">
                        @foreach ($snapshotBlocks as $block)
                            @php
                                $pid = (int) $block['header']['proposal_id'];
                            @endphp
                            @if ($several)
                                <h3 class="mt-2 text-xs font-bold uppercase tracking-wide {{ $muted }}" dir="auto">{{ $block['header']['proposal_name'] }}</h3>
                            @endif
                            @foreach ($block['indicator_choices'] ?? [] as $choice)
                                <label class="flex cursor-pointer items-start gap-2 py-0.5 text-sm">
                                    <input type="checkbox" class="mt-0.5 size-4 accent-primary" wire:click="toggleIndicator({{ $pid }}, {{ $choice['id'] }})" @checked(! in_array($choice['id'], $this->hiddenIndicators[$pid] ?? [], true)) data-test="indicator-{{ $pid }}-{{ $choice['id'] }}">
                                    <span dir="auto">{{ $choice['name'] }} <span class="text-xs tabular-nums {{ $muted }}" dir="ltr">{{ $choice['code'] }}</span></span>
                                </label>
                            @endforeach
                        @endforeach
                    </div>
                </div>
            @endif
            @if ($centerTotal > 1)
                <div x-data="{ open: false }" class="rounded-xl border border-panel-border bg-secondary-soft/20 dark:border-line dark:bg-surface-2">
                    <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-start font-semibold" data-test="fold-centers">
                        {{ __('donor_reports.special.which_centers') }}
                        <span class="text-xs font-normal {{ $muted }}">{{ $centerHidden === 0 ? __('donor_reports.special.all_of', ['count' => $centerTotal]) : __('donor_reports.special.some_of', ['shown' => $centerTotal - $centerHidden, 'total' => $centerTotal]) }}</span>
                    </button>
                    <div x-show="open" x-cloak class="flex flex-col gap-1 px-3 pb-3">
                        @foreach ($this->chosen as $proposal)
                            @if ($several)
                                <h3 class="mt-2 text-xs font-bold uppercase tracking-wide {{ $muted }}" dir="auto">{{ $proposal->name }}</h3>
                            @endif
                            @foreach ($this->programCenters($proposal) as $center)
                                <label class="flex cursor-pointer items-start gap-2 py-0.5 text-sm">
                                    <input type="checkbox" class="mt-0.5 size-4 accent-primary" wire:click="toggleCenter({{ $proposal->id }}, {{ $center->id }})" @checked(! in_array($center->id, $this->hiddenCenters[$proposal->id] ?? [], true)) data-test="center-{{ $proposal->id }}-{{ $center->id }}">
                                    <span dir="auto">{{ $center->label() }}</span>
                                </label>
                            @endforeach
                        @endforeach
                    </div>
                </div>
            @endif
            <flux:error name="hiddenCenters" />
            <flux:error name="parts" />
        </section>

        {{-- 5. Save and track --}}
        <section class="{{ $stepClass }}" data-builder-step="save">
            <h2 class="flex items-center gap-2 text-base font-bold">{!! $number(5) !!}{{ __('donor_reports.special.step_save') }}</h2>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                <x-ui.form-input wire:model.live.debounce.400ms="title" :label="__('donor_reports.special.report_name')" maxlength="255" class="sm:col-span-2 lg:col-span-1 xl:col-span-2" />
                <x-ui.form-segmented wire:model.live="audience" :label="__('donor_reports.special.for_whom')" class="sm:col-span-2 lg:col-span-1 xl:col-span-2"
                    :options="[['value' => 'donor', 'label' => __('donor_reports.special.audience.donor')], ['value' => 'internal', 'label' => __('donor_reports.special.audience.internal')]]" />
                <x-ui.form-input wire:model.live="dueOn" type="date" :label="__('funding_agreements.due')" required />
                <x-ui.form-select wire:model.live="responsibleEmployeeId" :label="__('donor_reports.responsible')" :placeholder="__('donor_reports.special.choose_person')" employees required />
                <x-ui.form-textarea wire:model="notes" :label="__('donor_reports.notes')" maxlength="2000" rows="2" class="sm:col-span-2 lg:col-span-1 xl:col-span-2" />
            </div>
            <flux:error name="responsibleEmployeeId" />
            <flux:error name="dueOn" />
        </section>

        {{-- Save bar: stays in reach at the bottom of the screen while the steps are long. Grey until ready, never a faded red. --}}
        <div class="sticky bottom-0 z-10 flex flex-col gap-2 rounded-b-panel border-t border-panel-border bg-white p-4 shadow-[0_-6px_16px_rgb(0_0_0/0.06)] dark:border-line dark:bg-surface-1" data-save-bar>
            <p class="text-xs {{ $muted }}" data-save-hint>{{ $this->missing === null ? __('donor_reports.special.save_ready') : __('donor_reports.special.need.'.$this->missing) }}</p>
            @if ($this->missing === null)
                <x-ui.button tone="primary" icon="check" wire:click="save" wire:loading.attr="disabled" wire:target="save" class="w-full justify-center" data-test="save-special-report">{{ __('donor_reports.save') }}</x-ui.button>
            @else
                <button type="button" disabled class="inline-flex min-h-10 w-full cursor-not-allowed items-center justify-center gap-2 rounded-lg bg-secondary-soft text-sm font-semibold text-secondary-medium dark:bg-surface-2 dark:text-ink-faint" data-test="save-special-report">
                    <flux:icon.check variant="mini" class="size-4" />{{ __('donor_reports.save') }}
                </button>
            @endif
        </div>
    @endif
</aside>
