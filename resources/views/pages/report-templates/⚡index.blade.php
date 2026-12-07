<?php

use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Enums\TemplateChangeRequestStatus;
use App\Models\HrEmployee;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Policies\ReportTemplatePolicy;
use App\Support\MonthlyReportNames;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\TemplateDirectory;
use App\Support\ReportTemplateQueue;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The Report templates list (Task 1.3): every template the user may see
| (TemplateDirectory::visibleTo) as a card at its place, found by place and
| proposals, never through a project. Only the MEAL Manager sees the status
| buttons, the places waiting for a reporting choice and the decision
| controls; MEAL officers and the other readers see their templates read-only.
| Placement decisions are authorized on the server; no money is queried.
*/
new #[Layout('layouts::desk'), Title('titles.report_templates')] class extends Component
{
    public const array GroupOptions = ['none', 'proposal', 'governorate', 'center', 'program'];

    /** How many cards show at first, and how many more each "Load more" adds. */
    public const int PageSize = 12;

    /** The governorate filter (HR city id); '' shows every governorate. */
    #[Url(except: '')]
    public string $city = '';

    /** The program filter (program id); '' shows every program. */
    #[Url(except: '')]
    public string $program = '';

    /** How the cards are grouped: none, proposal, governorate, center or program. */
    #[Url(except: 'none')]
    public string $groupBy = 'none';

    /** The status button pressed: pending (new template), lines (lines added), placement (reporting choice) or changes. Empty shows all. */
    #[Url(except: '')]
    public string $focus = '';

    #[Url(except: '')]
    public string $search = '';

    /** How many cards are shown; "Load more" adds PageSize, any filter or tab starts again. */
    public int $shown = self::PageSize;

    public function mount(): void
    {
        Gate::authorize('report-templates.view');
    }

    /** Whether the user is the MEAL Manager (builds templates, decides placements). */
    #[Computed]
    public function canBuild(): bool
    {
        return ReportTemplatePolicy::buildsTemplates(auth()->user());
    }

    /**
     * One card per template the user may see, at a fixed query count.
     *
     * @return list<array{id: int, template: ReportTemplate, status: ReportTemplateStatus, cityId: int, cityName: string|null, programId: int, programName: string|null, centerName: string|null, proposals: list<array{id: int, model: Proposal, name: string, number: string|null}>, lineCount: int, toConfirm: int, openRequests: int, category: string|null, fillers: string, haystack: string}>
     */
    #[Computed]
    public function rows(): array
    {
        $user = auth()->user();
        $templates = TemplateDirectory::visibleTo($user)
            ->with('proposals:id,name,slug,internal_project_number')
            ->withCount([
                'lines as confirmed_lines_count' => fn ($query) => $query->where('status', ReportTemplateLineStatus::Confirmed->value),
                'changeRequests as open_requests_count' => fn ($query) => $query->where('status', TemplateChangeRequestStatus::Open->value),
            ])
            ->orderBy('id')
            ->get();

        if ($templates->isEmpty()) {
            return [];
        }

        $parts = app(MonthlyReportNames::class)->placePartsFor($templates);
        $responsibles = app(MonthlyReportPreparers::class)->responsiblesByTemplate($templates);
        $employees = HrEmployee::query()->whereKey(array_values(array_unique(array_merge(...array_values($responsibles)))))
            ->get(HrEmployee::NameColumns)->pluck('name', 'id');
        $queue = collect(ReportTemplateQueue::rowsFor($user))->keyBy(fn (array $row): int => $row['template']->id);
        $storedFillers = ReportTemplateFiller::query()
            ->whereIn('report_template_id', $templates->modelKeys())
            ->with('user:id,hr_user_id')
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->get()
            ->groupBy('report_template_id');

        $rows = [];

        foreach ($templates as $template) {
            $queued = $queue->get($template->id);
            $storedNames = $storedFillers->get($template->id, collect())->map(fn (ReportTemplateFiller $filler): ?string => $filler->user?->name)->filter();
            $fillers = $storedNames->isNotEmpty() ? $storedNames->implode(', ') : $employees->only($responsibles[$template->id] ?? [])->implode(', ');
            $proposals = $template->proposals->sortBy('name')
                ->map(fn (Proposal $proposal): array => ['id' => $proposal->id, 'model' => $proposal, 'name' => $proposal->name, 'number' => $proposal->internal_project_number])->values()->all();
            $place = $parts[$template->id] ?? ['city' => null, 'program' => null, 'center' => null];

            $rows[] = [
                'id' => $template->id,
                'template' => $template,
                'status' => $template->status,
                'cityId' => $template->city_id,
                'cityName' => $place['city'],
                'programId' => $template->program_id,
                'programName' => $place['program'],
                'centerName' => $place['center'],
                'proposals' => $proposals,
                'lineCount' => (int) $template->confirmed_lines_count,
                'toConfirm' => (int) ($queued['pendingLineCount'] ?? 0),
                'openRequests' => (int) $template->open_requests_count,
                'category' => $queued === null ? null : ($template->status === ReportTemplateStatus::Pending ? 'pending' : 'lines'),
                'fillers' => $fillers,
                'haystack' => mb_strtolower(collect([$place['city'], $place['program'], $place['center'], $fillers, ...array_column($proposals, 'name')])->filter()->implode(' ')),
            ];
        }

        return $rows;
    }

    /**
     * The places waiting for a reporting choice; only the MEAL Manager has any.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function placementRows(): array
    {
        return $this->canBuild ? ReportTemplateQueue::placementRowsFor(auth()->user()) : [];
    }

    /**
     * The governorates present on the page, by name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $options = [];

        foreach ([...$this->rows, ...$this->placementRows] as $row) {
            if ($row['cityId'] !== null) {
                $options[$row['cityId']] = $row['cityName'] ?? __('common.unknown_city');
            }
        }

        asort($options);

        return $options;
    }

    /**
     * The programs present on the page, by name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function programOptions(): array
    {
        $options = [];

        foreach ([...$this->rows, ...$this->placementRows] as $row) {
            if ($row['programId'] !== null) {
                $options[$row['programId']] = (string) $row['programName'];
            }
        }

        asort($options);

        return $options;
    }

    /** The governorate filter as applied: an id not on the page reads as every governorate. */
    #[Computed]
    public function selectedCity(): string
    {
        return array_key_exists((int) $this->city, $this->cityOptions) ? $this->city : '';
    }

    /** The program filter as applied. */
    #[Computed]
    public function selectedProgram(): string
    {
        return array_key_exists((int) $this->program, $this->programOptions) ? $this->program : '';
    }

    /** The grouping as applied: an unknown value reads as none. */
    #[Computed]
    public function selectedGroupBy(): string
    {
        return in_array($this->groupBy, self::GroupOptions, true) ? $this->groupBy : 'none';
    }

    /** Open a tab; an unknown one, or the open one pressed again, goes back to All. */
    public function setFocus(string $focus): void
    {
        $this->focus = $this->focus === $focus || ! in_array($focus, ['pending', 'lines', 'placement', 'changes'], true) ? '' : $focus;
        $this->shown = self::PageSize;
    }

    public function loadMore(): void
    {
        $this->shown += self::PageSize;
    }

    /** A new filter, search or grouping starts the list from its first cards again. */
    public function updated(string $property): void
    {
        if (in_array($property, ['city', 'program', 'groupBy', 'search'], true)) {
            $this->shown = self::PageSize;
        }
    }

    public function clearFilters(): void
    {
        $this->shown = self::PageSize;
        $this->focus = '';
        $this->search = '';
        $this->city = '';
        $this->program = '';
    }

    /**
     * Whether a row passes the governorate, program and search filters.
     *
     * @param  array<string, mixed>  $row
     */
    private function passesFilters(array $row, string $haystack): bool
    {
        if ($this->selectedCity !== '' && $row['cityId'] !== (int) $this->selectedCity) {
            return false;
        }

        if ($this->selectedProgram !== '' && $row['programId'] !== (int) $this->selectedProgram) {
            return false;
        }

        $term = mb_strtolower(trim($this->search));

        return $term === '' || str_contains($haystack, $term);
    }

    /**
     * The cards that match the filters, whatever button is pressed. The
     * buttons count these, so a click shows exactly that many.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function matchingRows(): array
    {
        return array_values(array_filter($this->rows, fn (array $row): bool => $this->passesFilters($row, $row['haystack'])));
    }

    /**
     * The waiting places that match the filters.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function matchingPlacementRows(): array
    {
        return array_values(array_filter($this->placementRows, fn (array $row): bool => $this->passesFilters($row, mb_strtolower(collect([$row['name'], $row['cityName'], $row['centerName'], $row['programName']])->filter()->implode(' ')))));
    }

    /**
     * What each status button counts, and the number of cards.
     *
     * @return array{pending: int, lines: int, placement: int, changes: int, total: int}
     */
    #[Computed]
    public function focusCounts(): array
    {
        $counts = ['pending' => 0, 'lines' => 0, 'placement' => count($this->matchingPlacementRows), 'changes' => 0, 'total' => count($this->matchingRows)];

        foreach ($this->matchingRows as $row) {
            if ($row['category'] !== null) {
                $counts[$row['category']]++;
            }

            if ($this->canBuild && $row['openRequests'] > 0) {
                $counts['changes']++;
            }
        }

        return $counts;
    }

    /**
     * The cards the pressed button leaves.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function visibleRows(): array
    {
        return match ($this->focus) {
            '' => $this->matchingRows,
            'pending', 'lines' => array_values(array_filter($this->matchingRows, fn (array $row): bool => $row['category'] === $this->focus)),
            'changes' => $this->canBuild ? array_values(array_filter($this->matchingRows, fn (array $row): bool => $row['openRequests'] > 0)) : [],
            default => [],
        };
    }

    /**
     * The cards shown so far (Load more) in their groups: one group with no
     * heading when not grouped, otherwise one per proposal, governorate,
     * center or program.
     *
     * @return list<array{key: string, heading: string|null, rows: list<array<string, mixed>>}>
     */
    #[Computed]
    public function groups(): array
    {
        $mode = $this->selectedGroupBy;
        $shownRows = array_slice($this->visibleRows, 0, max(self::PageSize, $this->shown));

        if ($mode === 'none') {
            return $shownRows === [] ? [] : [['key' => 'all', 'heading' => null, 'rows' => $shownRows]];
        }

        $groups = [];

        foreach ($shownRows as $row) {
            $headings = match ($mode) {
                'proposal' => $row['proposals'] === [] ? [(string) __('report_templates.index.group_none')] : array_column($row['proposals'], 'name'),
                'governorate' => [$row['cityName'] ?? (string) __('common.unknown_city')],
                'center' => [$row['centerName'] ?? (string) __('report_templates.index.no_center')],
                default => [(string) ($row['programName'] ?? '')],
            };

            foreach ($headings as $heading) {
                $groups[$heading]['rows'][] = $row;
            }
        }

        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values(array_map(fn (string $heading, array $group): array => ['key' => md5($heading), 'heading' => $heading, 'rows' => $group['rows']], array_keys($groups), $groups));
    }
};
?>

@php
    $focusCounts = $this->focusCounts;
    $groups = $this->groups;
    $showPlacements = $this->canBuild && $focus === 'placement' && $this->matchingPlacementRows !== [];
    $visibleCount = count($this->visibleRows);
    $shownCount = min($visibleCount, max($this->shown, self::PageSize));
@endphp

<x-desk.register class="@container" heading-id="report-templates-heading" :title="__('titles.report_templates')" :count="$focusCounts['total']" data-report-template-queue>
    <x-slot:search>
        <x-desk.register-search :label="__('report_templates.queue.search')" :placeholder="__('report_templates.index.search_placeholder')" wire:model.live.debounce.300ms="search" data-test="queue-search" />
    </x-slot:search>

    <x-slot:filters>
        @if ($this->cityOptions !== [])
            <x-ui.header-filter-select :label="__('report_templates.index.governorate')" wire:model.live="city" :value="$this->selectedCity">
                <option value="">{{ __('report_templates.index.all_governorates') }}</option>
                @foreach ($this->cityOptions as $cityId => $cityName)
                    <option value="{{ $cityId }}">{{ $cityName }}</option>
                @endforeach
            </x-ui.header-filter-select>
        @endif
        @if ($this->programOptions !== [])
            <x-ui.header-filter-select :label="__('report_templates.index.program')" wire:model.live="program" :value="$this->selectedProgram">
                <option value="">{{ __('report_templates.index.all_programs') }}</option>
                @foreach ($this->programOptions as $programId => $programName)
                    <option value="{{ $programId }}">{{ $programName }}</option>
                @endforeach
            </x-ui.header-filter-select>
        @endif
        <x-ui.header-filter-select :label="__('report_templates.index.group_by')" wire:model.live="groupBy" :value="$this->selectedGroupBy">
            @foreach (self::GroupOptions as $option)
                <option value="{{ $option }}">{{ __('report_templates.index.group_'.$option) }}</option>
            @endforeach
        </x-ui.header-filter-select>
    </x-slot:filters>

    @if ($this->canBuild)
        <x-slot:actions>
            <x-ui.button tone="primary" size="sm" icon="plus" :href="route('report-templates.create')" wire:navigate data-new-template>{{ __('report_templates.index.new_template') }}</x-ui.button>
        </x-slot:actions>
    @endif

    @include('pages.report-templates._index-stats')

    @if ($this->rows === [] && $this->placementRows === [])
        <x-ui.empty-state icon="clipboard-document-check" :heading="__('report_templates.index.empty_heading')" :body="__('report_templates.index.empty_body')" />
    @else
        @if ($showPlacements)
            @include('pages.report-templates._index-placements')
        @elseif ($focus === 'placement')
            <x-ui.empty-state icon="check-circle" :heading="__('report_templates.index.placement_empty')" data-test="placement-empty" />
        @endif

        @if ($focus === '' && $this->canBuild && $focusCounts['placement'] > 0)
            <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border border-secondary-soft bg-white p-4 shadow-card dark:border-line dark:bg-surface-1 dark:shadow-raised" data-test="placement-notice">
                <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-primary text-base font-bold tabular-nums text-white" aria-hidden="true">{{ $focusCounts['placement'] }}</span>
                <div class="min-w-0 flex-1">
                    <p class="text-[15px] font-bold text-secondary-dark dark:text-ink">{{ trans_choice('report_templates.index.placement_notice_title', $focusCounts['placement'], ['count' => $focusCounts['placement']]) }}</p>
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.index.placement_notice_body') }}</p>
                </div>
                <x-ui.button tone="primary" size="sm" wire:click="setFocus('placement')" data-test="placement-notice-open">{{ __('report_templates.index.placement_notice_action') }}</x-ui.button>
            </div>
        @endif

        @if ($focus === 'placement')
            {{-- The waiting places have their own tab; the template cards stay under All and the other tabs. --}}
        @elseif ($groups === [] && ($focus === '' || in_array($focus, ['pending', 'lines'], true)))
            <x-ui.empty-state icon="clipboard-document-check" :heading="__('desk.register.nothing_matches')" :body="__('report_templates.index.empty_body')">
                <x-slot:action>
                    <x-ui.button tone="ghost" size="sm" wire:click="clearFilters" data-test="reset-filters">{{ __('common.reset_filters') }}</x-ui.button>
                </x-slot:action>
            </x-ui.empty-state>
        @elseif ($focus === 'changes' && $groups === [])
            <x-ui.empty-state icon="clipboard-document-check" :heading="__('report_templates.index.changes_empty')" data-test="changes-empty" />
        @elseif ($groups !== [])
            <div class="flex flex-col gap-4" wire:loading.class="opacity-60" wire:target="city,program,groupBy" data-tour="report-template-queue-list" data-group-count="{{ count($groups) }}">
                @foreach ($groups as $group)
                    @if ($group['heading'] === null)
                        @include('pages.report-templates._index-cards', ['cards' => $group['rows'], 'prefix' => 'all'])
                    @else
                        <div data-group-heading="{{ $group['heading'] }}" wire:key="group-{{ $group['key'] }}">
                            <x-ui.group-header :label="$group['heading']" :count="count($group['rows'])" :storage-key="'rt-group-'.$this->selectedGroupBy.'-'.$group['key']">
                                @include('pages.report-templates._index-cards', ['cards' => $group['rows'], 'prefix' => $group['key'], 'padded' => true])
                            </x-ui.group-header>
                        </div>
                    @endif
                @endforeach
            </div>

            <div class="mt-4 flex flex-col items-center gap-2" data-test="load-more-bar">
                <p class="text-xs text-secondary-medium tabular-nums dark:text-ink-muted" data-test="shown-count">{{ __('report_templates.index.shown_count', ['shown' => $shownCount, 'total' => $visibleCount]) }}</p>
                @if ($shownCount < $visibleCount)
                    <x-ui.button tone="secondary" size="sm" icon="chevron-down" wire:click="loadMore" wire:target="loadMore" wire:loading.attr="disabled" data-test="load-more">
                        {{ __('report_templates.index.load_more', ['count' => min(self::PageSize, $visibleCount - $shownCount)]) }}
                    </x-ui.button>
                @endif
            </div>
        @endif
    @endif
</x-desk.register>
