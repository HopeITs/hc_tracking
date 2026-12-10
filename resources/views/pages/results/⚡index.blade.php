<?php

use App\Enums\ResultType;
use App\Livewire\Concerns\Indicators\ManagesIndicatorReadings;
use App\Livewire\Concerns\Results\BuildsResultsFramework;
use App\Livewire\Concerns\Results\BuildsResultsTree;
use App\Livewire\Concerns\Results\ManagesProgramRisks;
use App\Livewire\Concerns\Results\ManagesResultForm;
use App\Models\Indicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\Result;
use App\Support\MonthlyReportLineBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts::desk'), Title('titles.results_framework')] class extends Component {
    use BuildsResultsFramework;
    use BuildsResultsTree;
    use ManagesIndicatorReadings;
    use ManagesProgramRisks;
    use ManagesResultForm;

    #[Url(except: '')]
    public string $search = '';

    /** '' every program, 'none' the framework outside every program, an id one program. */
    #[Url(except: '')]
    public string $program = '';

    /** The proposal logframes section's own search, apart from the top bar's. */
    #[Url(as: 'psearch', except: '')]
    public string $proposalSearch = '';

    /** A program id, or '' for every program: proposal logframes only. */
    #[Url(as: 'pprogram', except: '')]
    public string $proposalProgram = '';

    /** A donor id, or '' for every donor: proposal logframes only. */
    #[Url(as: 'pdonor', except: '')]
    public string $proposalDonor = '';

    /**
     * Statements whose folded drawer or branch was opened: only those draw
     * their indicators and children (x-ui.framework-node `lazy`).
     *
     * @var list<int>
     */
    public array $openedNodes = [];

    public function openNode(int $resultId): void
    {
        if (! in_array($resultId, $this->openedNodes, true)) {
            $this->openedNodes[] = $resultId;
        }
    }

    /**
     * `?program=<id>&create=1` (the logframe-missing alert, T14) opens the
     * create form for that program's framework, starting at impact. Read once
     * here rather than bound with #[Url], so closing the dialog and refreshing
     * does not reopen it. Anything else in the link is ignored.
     */
    public function mount(): void
    {
        $programId = request()->integer('program');

        if (request()->query('create') !== '1' || $programId <= 0 || ! Gate::allows('results.create') || ! Program::query()->whereKey($programId)->exists()) {
            return;
        }

        $this->openCreateModal();
        $this->resultProgramId = (string) $programId;
        $this->resultType = ResultType::Impact->value;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->program = '';
    }

    public function clearProposalFilters(): void
    {
        $this->proposalSearch = '';
        $this->proposalProgram = '';
        $this->proposalDonor = '';
    }

    /**
     * This page reads and writes program frameworks only. A proposal's
     * framework, even one started from a program's, lives on that proposal.
     *
     * @return Builder<Result>
     */
    protected function frameworkResults(): Builder
    {
        return Result::query()->programFramework();
    }

    /** @return Builder<Indicator> */
    protected function readingIndicators(): Builder
    {
        return Indicator::query()->whereIn('result_id', $this->frameworkResults()->select('id'));
    }

    protected function authorizeReadingPeriod(Indicator $indicator, CarbonImmutable $date): void
    {
        if (app(MonthlyReportLineBuilder::class)->canCarryMeasurement($indicator, $date)) {
            throw ValidationException::withMessages(['progressDate' => __('indicators.measurement_belongs_in_monthly_report')]);
        }
    }

    protected function forgetIndicators(): void
    {
        $this->forgetFramework();
    }

    #[On('framework-target-saved')]
    public function refreshFrameworkTargets(): void
    {
        $this->forgetFramework();
    }

    /**
     * Programs that carry a framework, read from the loaded results (no
     * query), so the filter only offers a choice that shows something.
     *
     * @return Collection<int, Program>
     */
    #[Computed]
    public function frameworkProgramOptions(): Collection
    {
        return $this->allResults
            ->map(fn (Result $result): ?Program => $result->program)
            ->filter()
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /** Whether any program-framework statement sits outside every program. */
    #[Computed]
    public function hasUnassignedFramework(): bool
    {
        return $this->allResults->contains(fn (Result $result): bool => $result->program_id === null);
    }

    /**
     * Every proposal that owns a framework and that the user may open, by
     * name, with the programs its statements belong to and its donors. The
     * section's own filters narrow it in memory (proposalFrameworks); the
     * top bar's search and program filter never touch it (user, 2026-12-07).
     * Each card opens the proposal page on its logframe (user, 2026-12-04:
     * never a center). Only proposals the user may open are listed
     * (ProposalPolicy::view: proposals.view, its reviewer or a center's
     * responsible), so a card never leads nowhere.
     *
     * @return Collection<int, array{id: int, name: string, href: string, program_ids: list<int>, donor_ids: list<int>, donors: array<int, string>}>
     */
    #[Computed]
    public function allProposalFrameworks(): Collection
    {
        $user = auth()->user();
        $mayViewProposals = $user->can('proposals.view');

        $proposals = Proposal::query()
            ->select(['id', 'slug', 'name'])
            ->whereHas('results')
            ->with('donorNames:donors.id,donors.name')
            ->when(! $mayViewProposals, fn (Builder $query): Builder => $query->with('reviewers:id,proposal_id,employee_id'))
            ->orderBy('name')
            ->get()
            ->filter(fn (Proposal $proposal): bool => $mayViewProposals || $user->can('view', $proposal));

        $programsByProposal = Result::query()
            ->whereIn('proposal_id', $proposals->modelKeys())
            ->whereNotNull('program_id')
            ->distinct()
            ->get(['proposal_id', 'program_id'])
            ->groupBy('proposal_id')
            ->map(fn (Collection $rows): array => array_values(array_map(intval(...), $rows->pluck('program_id')->unique()->all())));

        return $proposals
            ->map(fn (Proposal $proposal): array => [
                'id' => $proposal->id,
                'name' => $proposal->name,
                'href' => route('proposals.show', ['proposal' => $proposal, 'ptab' => 'logframe']),
                'program_ids' => $programsByProposal->get($proposal->id, []),
                'donor_ids' => array_values(array_map(intval(...), $proposal->donorNames->modelKeys())),
                'donors' => $proposal->donorNames->mapWithKeys(fn ($donor): array => [$donor->id => (string) $donor->name])->all(),
            ])
            ->values()
            ->toBase();
    }

    /**
     * The proposal logframes the section's search, program and donor leave.
     *
     * @return Collection<int, array{id: int, name: string, href: string, program_ids: list<int>, donor_ids: list<int>, donors: array<int, string>}>
     */
    #[Computed]
    public function proposalFrameworks(): Collection
    {
        $needle = mb_strtolower(trim($this->proposalSearch));
        $programId = (int) $this->proposalProgram;
        $donorId = (int) $this->proposalDonor;

        return $this->allProposalFrameworks
            ->filter(fn (array $row): bool => ($needle === '' || str_contains(mb_strtolower($row['name']), $needle))
                && ($programId === 0 || in_array($programId, $row['program_ids'], true))
                && ($donorId === 0 || in_array($donorId, $row['donor_ids'], true)))
            ->values();
    }

    /**
     * The programs the proposal logframes belong to, by name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function proposalProgramOptions(): array
    {
        $ids = $this->allProposalFrameworks->pluck('program_ids')->flatten()->unique()->all();
        $names = array_intersect_key(Program::namesById(), array_flip($ids));
        natcasesort($names);

        return $names;
    }

    /**
     * The donors of the proposal logframes, by name. Names only, no money.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function proposalDonorOptions(): array
    {
        $names = $this->allProposalFrameworks->reduce(fn (array $carry, array $row): array => $carry + $row['donors'], []);
        natcasesort($names);

        return $names;
    }
};
?>

@php
    $filtersAreActive = $search !== '' || $program !== '';
    $groups = $this->groupedRoots;
    $proposalFrameworks = $this->proposalFrameworks;
@endphp

<x-desk.register class="@container/directory" heading-id="results-framework-heading" :title="__('common.results_framework')" :count="$groups->count()">
        <x-slot:search>
            <x-desk.register-search :label="__('results_framework.search_the_framework')" :placeholder="__('results_framework.search_programs_or_proposals')" wire:model.live.debounce.300ms="search" />
        </x-slot:search>
        <x-slot:filters>
            <x-ui.header-filter-select :label="__('common.program')" wire:model.live="program" :value="$program">
                <option value="">{{ __('common.all_programs') }}</option>
                @foreach ($this->frameworkProgramOptions as $programOption)
                    <option value="{{ $programOption->id }}">{{ $programOption->name }}</option>
                @endforeach
                @if ($this->hasUnassignedFramework)
                    <option value="none">{{ __('common.unassigned') }}</option>
                @endif
            </x-ui.header-filter-select>
        </x-slot:filters>

        <x-slot:actions>
            @can('results.create')<x-ui.button tone="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-result-button" data-quick-create>
                {{ __('results_framework.add_result') }}
            </x-ui.button>@endcan
        </x-slot:actions>

    @if ($filtersAreActive)
        <div>
            <flux:button size="sm" variant="ghost" class="text-secondary-medium! dark:text-ink-muted!" wire:click="clearFilters">{{ __('common.reset_filters') }}</flux:button>
        </div>
    @endif

    @if ($groups->isEmpty() && $this->allProposalFrameworks->isEmpty())
        <x-ui.panel>
            <x-ui.empty-state
                icon="chart-bar"
                :heading="$filtersAreActive ? __('results_framework.no_matching_results') : __('common.no_results_yet')"
                :body="$filtersAreActive ? __('common.change_the_search_or_filters_and_try_again') : __('results_framework.add_the_first_impact_statement_to_start_the_logframe')"
            >
                <x-slot:action>
                    @if ($filtersAreActive || auth()->user()->can('results.create'))<x-ui.button tone="primary" :icon="$filtersAreActive ? 'arrow-path' : 'plus'" wire:click="{{ $filtersAreActive ? 'clearFilters' : 'openCreateModal' }}">
                        {{ $filtersAreActive ? __('common.reset_filters') : __('results_framework.add_result') }}
                    </x-ui.button>@endif
                </x-slot:action>
            </x-ui.empty-state>
        </x-ui.panel>
    @else
        @if ($groups->isEmpty() && $filtersAreActive)
            <p class="type-meta text-secondary-medium dark:text-ink-muted" data-test="program-logframes-none">{{ __('results_framework.no_matching_results') }}</p>
        @endif
        @include('pages.results._index-cascade')
        @include('pages.results._index-proposal-cards')
    @endif

    @include('pages.results._index-result-modal')
    @include('pages.results._index-risk-modal')
    @include('pages.indicators._index-reading-modal')

    <livewire:indicators.quick-form :open-on-load="request()->boolean('newIndicator')" :initial-location-id="request()->integer('location') ?: null" />
    <livewire:targets.framework-form :open-on-load="request()->boolean('newTarget')" :initial-indicator-id="request()->integer('targetIndicator') ?: null" />

    <x-ui.confirm-modal
        permanent
        wire:model="showDeleteModal"
        close="cancelDelete"
        :title="__('results_framework.delete_this_result')"
        :message="__('results_framework.only_a_result_with_no_nested_results_and_no_indicators_can_b')"
        confirm="deleteResult"
        :confirm-label="__('results_framework.delete_result')"
        confirm-test="confirm-delete-result"
    />
</x-desk.register>
