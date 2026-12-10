<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Centers;

use App\Actions\Locations\SaveCenter;
use App\Enums\AssignmentStatus;
use App\Enums\LocationState;
use App\Enums\ProposalKind;
use App\Enums\ProposalStatus;
use App\Livewire\Concerns\FiltersByStrategy;
use App\Models\ActivitySchedule;
use App\Models\HrCenter;
use App\Models\HrCity;
use App\Models\HrEmployee;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\ReportTemplate;
use App\Models\Risk;
use App\Models\User;
use App\Support\Like;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;

/**
 * The Centers register (spec 2026-12-09 §3.3, revised 2026-12-10): one card
 * per physical center (`proposal_locations` row) the viewer may see, with
 * its filters. A center has no page of its own, so each card opens its card
 * on its proposal (`ProposalLocation::url()`).
 *
 * Who sees what (the rules `ProposalPolicy::view` opens a center's proposal
 * on): `proposals.view` sees every center; `proposals.view-funded` the
 * centers of proposals the donor approved; anyone the centers they are the
 * responsible of, and the centers of the programs they manage once the
 * donor approved the proposal.
 *
 * Search, filters, the state filter and the order all run in SQL, and only
 * the `$shown` cards of the page are loaded and read (state, names); the
 * total and the figures are counts. So a keystroke or "Show more" costs the
 * same number of queries however many centers there are. The state filter
 * mirrors `ProposalLocation::state()` (`whereLocationState()`), built on the
 * P0 scopes `stopped()` and `waitingForTemplate()`.
 *
 * `?strategy=<id>` (FiltersByStrategy, reached from a strategy's centers
 * count) keeps the centers whose program belongs to that strategy, shown as
 * a removable chip; it replaced the old Projects list's strategy filter.
 *
 * Used by pages/centers/⚡index.
 *
 * @property string $search
 * @property string $state
 * @property string $program
 * @property string $city
 * @property string $proposal
 * @property string $responsible
 * @property bool $mine
 * @property int $shown
 * @property-read list<array<string, mixed>> $centerCards  #[Computed] centerCards()
 * @property-read int $centerTotal  #[Computed] centerTotal()
 * @property-read Collection<int, Proposal> $creatableProposals  #[Computed] creatableProposals()
 * @property-read array{programs: array<int, string>, cities: array<int, string>, proposals: array<int, string>, responsibles: array<int, string>} $centerFilterOptions  #[Computed] centerFilterOptions()
 */
trait ReadsCenters
{
    use FiltersByStrategy;

    /** How many cards are drawn at first, and added by "Show more". */
    public const int CenterPageSize = 30;

    public function loadMoreCenters(): void
    {
        $this->shown += self::CenterPageSize;
    }

    public function toggleMine(): void
    {
        $this->mine = ! $this->mine;
        $this->shown = self::CenterPageSize;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->state = '';
        $this->program = '';
        $this->city = '';
        $this->proposal = '';
        $this->responsible = '';
        $this->strategy = '';
        $this->mine = false;
        $this->shown = self::CenterPageSize;
        unset($this->strategyFilter, $this->strategyProgramIds);
    }

    /**
     * The strategy chip's ✕: this register shows cards a page at a time, so
     * it starts from its first cards again (FiltersByStrategy's own version
     * resets a paginator this page does not have).
     */
    public function clearStrategyFilter(): void
    {
        $this->strategy = '';
        $this->shown = self::CenterPageSize;
        unset($this->strategyFilter, $this->strategyProgramIds);
    }

    /**
     * A new search or filter starts the list from its first cards again.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'state', 'program', 'city', 'proposal', 'responsible', 'strategy'], true)) {
            $this->shown = self::CenterPageSize;
        }
    }

    public function filtersAreActive(): bool
    {
        return trim($this->search) !== '' || $this->state !== '' || $this->program !== '' || $this->city !== ''
            || $this->proposal !== '' || $this->responsible !== '' || $this->strategyFilter !== null || $this->mine;
    }

    /**
     * The cards drawn now: the first `$shown` centers matching the search
     * and filters, running first, everything still ahead next, stopped and
     * ended last; then by proposal.
     *
     * @return list<array{id: int, row: ProposalLocation, name: string, proposal: string, state: LocationState, responsible: string|null, answer: string|null, beneficiaries: int|null, split: array{men: int, women: int, boys: int, girls: int}|null, joinedOn: CarbonImmutable|null, stoppedOn: CarbonImmutable|null, stopped: bool, restartable: bool, url: string, canEdit: bool, canDelete: bool, canStop: bool}>
     */
    #[Computed]
    public function centerCards(): array
    {
        $user = $this->centersViewer();
        $today = CarbonImmutable::today();
        $rows = $this->orderedCenters($this->filteredCenters(withState: true), $today)
            ->with(['proposal', 'program', 'city', 'centers', 'ownerAssignment'])
            ->limit(max(self::CenterPageSize, $this->shown))
            ->get();

        $employees = $this->centerFilterOptions['responsibles'];
        $mayWrite = $this->mayWriteCenters($user);
        $rightsByProposal = [];

        foreach ($rows as $row) {
            $proposal = $row->proposal;

            // One answer per proposal: the rows of one proposal share it.
            if ($mayWrite && $proposal !== null) {
                $rightsByProposal[$proposal->id] ??= SaveCenter::mayEditRowsOf($user, $proposal);
            }
        }

        $deletable = $this->deletableCenterIds($rows->filter(fn (ProposalLocation $row): bool => ($rightsByProposal[$row->proposal_id] ?? false)
            && $row->proposal?->status->isApprovedByDonor() === false));

        return array_values($rows->map(function (ProposalLocation $row) use ($today, $employees, $user, $rightsByProposal, $deletable): array {
            $proposal = $row->proposal;
            $funded = $proposal?->status->isApprovedByDonor() === true;
            $parts = [$row->target_men, $row->target_women, $row->target_boys, $row->target_girls];

            return [
                'id' => $row->id,
                'row' => $row,
                'name' => $this->centerName($row),
                'proposal' => (string) ($proposal->name ?? ''),
                'state' => $row->state($today),
                'responsible' => $row->responsible_employee_id === null ? null : ($employees[(int) $row->responsible_employee_id] ?? '#'.$row->responsible_employee_id),
                'answer' => match ($row->ownerAssignment?->status) {
                    AssignmentStatus::Acknowledged => 'accepted',
                    AssignmentStatus::Rejected => 'declined',
                    default => $row->responsible_employee_id === null ? null : 'pending',
                },
                'beneficiaries' => $row->target_beneficiaries,
                'split' => in_array(null, $parts, true) ? null : ['men' => (int) $parts[0], 'women' => (int) $parts[1], 'boys' => (int) $parts[2], 'girls' => (int) $parts[3]],
                'joinedOn' => $funded ? $row->periodStart() : null,
                'stoppedOn' => $this->stopDateOf($row),
                'stopped' => $row->hasStopped($today),
                'restartable' => $this->carriesAStop($row),
                'url' => $row->url(),
                'canEdit' => $rightsByProposal[$row->proposal_id] ?? false,
                'canDelete' => in_array($row->id, $deletable, true),
                'canStop' => $funded && Gate::forUser($user)->allows('stop', $row),
            ];
        })->all());
    }

    /**
     * How many centers match the search and every filter.
     */
    #[Computed]
    public function centerTotal(): int
    {
        return $this->filteredCenters(withState: true)->count();
    }

    /**
     * How many of the matching centers run, wait or have stopped, for the
     * register's figures line. Every filter but the state applies, so the
     * line stays the picture the state filter chooses from.
     *
     * @return array{running: int, waiting: int, stopped: int}
     */
    #[Computed]
    public function centerFigures(): array
    {
        $today = CarbonImmutable::today();
        $count = fn (array $states): int => $this->filteredCenters(withState: false)
            ->where(function (Builder $any) use ($states, $today): void {
                foreach ($states as $state) {
                    $any->orWhere(fn (Builder $one) => $this->whereLocationState($one, $state, $today));
                }
            })
            ->count();

        return [
            'running' => $count([LocationState::Running]),
            'waiting' => $count([...LocationState::waiting(), LocationState::Declined]),
            'stopped' => $count([LocationState::Stopped]),
        ];
    }

    /**
     * The choices of the program, city, proposal and responsible filters:
     * only what the viewer's centers hold, each name read once.
     *
     * @return array{programs: array<int, string>, cities: array<int, string>, proposals: array<int, string>, responsibles: array<int, string>}
     */
    #[Computed]
    public function centerFilterOptions(): array
    {
        $rows = $this->visibleCenters()
            ->toBase()
            ->distinct()
            ->get(['proposal_locations.proposal_id', 'proposal_locations.city_id', 'proposal_locations.program_id', 'proposal_locations.responsible_employee_id']);

        $ids = fn (string $column): array => $rows->pluck($column)->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();

        $programs = [];

        foreach ($ids('program_id') as $programId) {
            $programs[$programId] = Program::nameOf($programId);
        }

        $cities = HrCity::query()->whereKey($ids('city_id'))->get(['id', 'name_en', 'name_ar'])
            ->mapWithKeys(fn (HrCity $city): array => [(int) $city->id => (string) $city->name])
            ->all();
        $proposals = Proposal::query()->whereKey($ids('proposal_id'))->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, mixed $id): array => [(int) $id => (string) $name])
            ->all();
        $responsibles = HrEmployee::query()->whereKey($ids('responsible_employee_id'))->get(HrEmployee::NameColumns)
            ->mapWithKeys(fn (HrEmployee $employee): array => [(int) $employee->id => (string) $employee->name])
            ->all();

        asort($programs, SORT_NATURAL | SORT_FLAG_CASE);
        asort($cities, SORT_NATURAL | SORT_FLAG_CASE);
        asort($proposals, SORT_NATURAL | SORT_FLAG_CASE);
        asort($responsibles, SORT_NATURAL | SORT_FLAG_CASE);

        return ['programs' => $programs, 'cities' => $cities, 'proposals' => $proposals, 'responsibles' => $responsibles];
    }

    /**
     * The proposals a center may be added to: every one the viewer sees that
     * `SaveCenter::canCreateOn()` allows, by name. Before asking, SQL leaves
     * out what that rule always refuses (payroll; a proposal the donor
     * approved for someone without `proposals.update`), so the proposal
     * rules are asked about few proposals.
     *
     * @return Collection<int, Proposal>
     */
    #[Computed]
    public function creatableProposals(): Collection
    {
        $user = $this->centersViewer();

        if (! $this->mayWriteCenters($user)) {
            return new Collection;
        }

        $query = Proposal::query()->where('kind', '!=', ProposalKind::Payroll->value);

        if (! $user->can('proposals.update')) {
            $query->whereNotIn('status', self::statusValues(ProposalStatus::approvedByDonor()));
        }

        if (! $user->can('proposals.view')) {
            $query->where(fn (Builder $visible) => $visible
                ->when($user->can('proposals.view-funded'), fn (Builder $funded) => $funded
                    ->whereIn('status', self::statusValues(ProposalStatus::approvedByDonor())))
                ->orWhereIn('id', ProposalLocation::query()
                    ->select('proposal_id')
                    ->where('responsible_employee_id', $user->employee_id ?? 0)));
        }

        return $query->orderBy('name')->orderBy('id')->get()
            ->filter(fn (Proposal $proposal): bool => SaveCenter::canCreateOn($user, $proposal))
            ->values();
    }

    /**
     * Whether the viewer may add a center anywhere: there is a proposal
     * `SaveCenter::canCreateOn()` allows them to add one to.
     */
    #[Computed]
    public function canAddCenters(): bool
    {
        return $this->creatableProposals->isNotEmpty();
    }

    /**
     * The centers the viewer may see, before any search or filter.
     *
     * @return Builder<ProposalLocation>
     */
    protected function visibleCenters(): Builder
    {
        $user = $this->centersViewer();
        $query = ProposalLocation::query();

        if ($user->can('proposals.view')) {
            return $query;
        }

        $funded = self::statusValues(ProposalStatus::approvedByDonor());
        $managed = $user->managedProgramIds();

        return $query->where(fn (Builder $visible) => $visible
            ->when($user->can('proposals.view-funded'), fn (Builder $either) => $either->whereHas('proposal', fn (Builder $proposal) => $proposal->whereIn('status', $funded)))
            // The responsible opens their center's proposal at any stage.
            ->when($user->employee_id !== null, fn (Builder $either) => $either->orWhere('proposal_locations.responsible_employee_id', $user->employee_id))
            // A program's manager answers for its centers, but opens a proposal only once it is funded.
            ->when($managed !== [], fn (Builder $either) => $either->orWhere(fn (Builder $program) => $program
                ->whereIn('proposal_locations.program_id', $managed)
                ->whereHas('proposal', fn (Builder $proposal) => $proposal->whereIn('status', $funded))))
            ->orWhereRaw('1 = 0'));
    }

    /**
     * The visible centers narrowed by the search and every filter.
     *
     * @return Builder<ProposalLocation>
     */
    protected function filteredCenters(bool $withState): Builder
    {
        $search = Like::term($this->search);
        $words = $this->searchedCenterIds();
        $state = $withState ? LocationState::tryFrom($this->state) : null;

        return $this->visibleCenters()
            ->when($search !== '', fn (Builder $query) => $query->where(Like::everyWord($search, fn ($row, string $word) => $row
                ->whereIn('proposal_locations.city_id', $words['cities'][$word] ?? [])
                ->orWhereIn('proposal_locations.program_id', $words['programs'][$word] ?? [])
                ->orWhereIn('proposal_locations.id', ProposalLocationCenter::query()->select('proposal_location_id')->whereIn('center_id', $words['centers'][$word] ?? []))
                ->orWhereIn('proposal_locations.proposal_id', Proposal::query()->select('id')->where(Like::word('name', $word))))))
            ->when(ctype_digit($this->program), fn (Builder $query) => $query->where('proposal_locations.program_id', (int) $this->program))
            ->when($this->strategyFilter !== null, fn (Builder $query) => $query->whereIn('proposal_locations.program_id', Program::query()->select('id')->where('strategy_id', $this->strategyFilter->id)))
            ->when(ctype_digit($this->city), fn (Builder $query) => $query->where('proposal_locations.city_id', (int) $this->city))
            ->when(ctype_digit($this->proposal), fn (Builder $query) => $query->where('proposal_locations.proposal_id', (int) $this->proposal))
            ->when(ctype_digit($this->responsible), fn (Builder $query) => $query->where('proposal_locations.responsible_employee_id', (int) $this->responsible))
            ->when($this->mine, fn (Builder $query) => $query->whereIn('proposal_locations.id', $this->centersViewer()->ownedLocationIds()))
            ->when($state !== null, fn (Builder $query) => $query->where(fn (Builder $one) => $this->whereLocationState($one, $state, CarbonImmutable::today())));
    }

    /**
     * Keep the centers in a state on a day: the SQL twin of
     * `ProposalLocation::state()`, in its order (not funded; final reports
     * or completed; stopped; declined; waiting for the responsible; waiting
     * for MEAL's template; then the period: running, not started, ended).
     * A paused center (HR closed its center) reads its state like any other,
     * as `state()` does.
     *
     * @param  Builder<ProposalLocation>  $query
     */
    protected function whereLocationState(Builder $query, LocationState $state, CarbonImmutable $day): void
    {
        $delivering = [ProposalStatus::Approved->value, ProposalStatus::Active->value];
        $stopped = ProposalLocation::query()->stopped($day)->select('proposal_locations.id');

        if ($state === LocationState::NotFunded) {
            $query->whereDoesntHave('proposal', fn (Builder $proposal) => $proposal->whereIn('status', self::statusValues(ProposalStatus::approvedByDonor())));

            return;
        }

        if ($state === LocationState::Ended) {
            $query->where(fn (Builder $ended) => $ended
                ->whereHas('proposal', fn (Builder $proposal) => $proposal->whereIn('status', [ProposalStatus::FinalReports->value, ProposalStatus::Completed->value]))
                ->orWhereIn('proposal_locations.id', $this->readyCenters($day)
                    ->whereNot(fn (Builder $holds) => $this->whereWindowHolds($holds, $day))
                    ->whereNot(fn (Builder $later) => $this->whereWindowStartsAfter($later, $day))
                    ->select('proposal_locations.id')));

            return;
        }

        $query->whereHas('proposal', fn (Builder $proposal) => $proposal->whereIn('status', $delivering));

        if ($state === LocationState::Stopped) {
            $query->stopped($day);

            return;
        }

        $query->whereNotIn('proposal_locations.id', $stopped);

        match ($state) {
            LocationState::Declined => $query->whereHas('ownerAssignment', fn (Builder $assignment) => $assignment->where('status', AssignmentStatus::Rejected->value)),
            LocationState::WaitingForResponsible => $query->whereDoesntHave('ownerAssignment', fn (Builder $assignment) => $assignment
                ->whereIn('status', [AssignmentStatus::Acknowledged->value, AssignmentStatus::Rejected->value])),
            LocationState::WaitingForTemplate => $query
                ->whereHas('ownerAssignment', fn (Builder $assignment) => $assignment->where('status', AssignmentStatus::Acknowledged->value))
                ->waitingForTemplate(),
            LocationState::Running => $query->whereIn('proposal_locations.id', $this->readyCenters($day)
                ->where(fn (Builder $holds) => $this->whereWindowHolds($holds, $day))
                ->select('proposal_locations.id')),
            default => $query->whereIn('proposal_locations.id', $this->readyCenters($day)
                ->whereNot(fn (Builder $holds) => $this->whereWindowHolds($holds, $day))
                ->where(fn (Builder $later) => $this->whereWindowStartsAfter($later, $day))
                ->select('proposal_locations.id')),
        };
    }

    /**
     * Centers past every gate before their period: the proposal is approved
     * or active, the center is not stopped, its responsible accepted and
     * MEAL confirmed its template.
     *
     * @return Builder<ProposalLocation>
     */
    private function readyCenters(CarbonImmutable $day): Builder
    {
        return ProposalLocation::query()
            ->whereHas('proposal', fn (Builder $proposal) => $proposal->whereIn('status', [ProposalStatus::Approved->value, ProposalStatus::Active->value]))
            ->whereNotIn('proposal_locations.id', ProposalLocation::query()->stopped($day)->select('proposal_locations.id'))
            ->whereHas('ownerAssignment', fn (Builder $assignment) => $assignment->where('status', AssignmentStatus::Acknowledged->value))
            ->whereNotNull('proposal_locations.template_confirmed_at');
    }

    /**
     * The register's order in SQL: running first, everything still ahead
     * next, stopped and ended last; then by proposal name and the form's
     * order.
     *
     * @param  Builder<ProposalLocation>  $query
     * @return Builder<ProposalLocation>
     */
    private function orderedCenters(Builder $query, CarbonImmutable $day): Builder
    {
        $inState = fn (LocationState ...$states) => ProposalLocation::query()
            ->from('proposal_locations as order_row')
            ->selectRaw('count(*)')
            ->whereColumn('order_row.id', 'proposal_locations.id')
            ->whereIn('order_row.id', ProposalLocation::query()->select('proposal_locations.id')->where(function (Builder $any) use ($states, $day): void {
                foreach ($states as $state) {
                    $any->orWhere(fn (Builder $one) => $this->whereLocationState($one, $state, $day));
                }
            }));

        return $query
            ->orderByDesc($inState(LocationState::Running))
            ->orderBy($inState(LocationState::Stopped, LocationState::Ended))
            ->orderBy(Proposal::query()->select('name')->whereColumn('proposals.id', 'proposal_locations.proposal_id'))
            ->orderBy('proposal_locations.sort')
            ->orderBy('proposal_locations.id');
    }

    /**
     * One window of the center (an HR center's, or the row's own when it has
     * none) holds the day, and the proposal has not ended: the window part
     * of the `running()` scope.
     *
     * @param  Builder<ProposalLocation>  $query
     */
    private function whereWindowHolds(Builder $query, CarbonImmutable $day): void
    {
        $date = $day->toDateString();

        $query->whereExists(fn (QueryBuilder $proposal) => $proposal->selectRaw('1')
            ->from('proposals as hold_p')
            ->whereColumn('hold_p.id', 'proposal_locations.proposal_id')
            ->whereRaw('(coalesce(hold_p.extended_date_end, hold_p.actual_date_end, hold_p.planned_date_end) is null or coalesce(hold_p.extended_date_end, hold_p.actual_date_end, hold_p.planned_date_end) >= ?)', [$date])
            ->where(fn (QueryBuilder $window) => $window
                ->where(fn (QueryBuilder $row) => $row
                    ->whereNotExists(fn (QueryBuilder $center) => $center->selectRaw('1')->from('proposal_location_centers as hold_c0')->whereColumn('hold_c0.proposal_location_id', 'proposal_locations.id'))
                    ->whereRaw('(coalesce(proposal_locations.joined_on, hold_p.actual_date_begin, hold_p.planned_date_begin) is null or coalesce(proposal_locations.joined_on, hold_p.actual_date_begin, hold_p.planned_date_begin) <= ?)', [$date])
                    ->where(fn (QueryBuilder $stop) => $stop->whereNull('proposal_locations.stopped_on')->orWhere('proposal_locations.stopped_on', '>=', $date)))
                ->orWhereExists(fn (QueryBuilder $center) => $center->selectRaw('1')
                    ->from('proposal_location_centers as hold_c')
                    ->whereColumn('hold_c.proposal_location_id', 'proposal_locations.id')
                    ->whereRaw('(coalesce(hold_c.joined_on, hold_p.actual_date_begin, hold_p.planned_date_begin) is null or coalesce(hold_c.joined_on, hold_p.actual_date_begin, hold_p.planned_date_begin) <= ?)', [$date])
                    ->where(fn (QueryBuilder $stop) => $stop->whereNull('hold_c.stopped_on')->orWhere('hold_c.stopped_on', '>=', $date)))));
    }

    /**
     * One window of the center starts after the day.
     *
     * @param  Builder<ProposalLocation>  $query
     */
    private function whereWindowStartsAfter(Builder $query, CarbonImmutable $day): void
    {
        $date = $day->toDateString();

        $query->whereExists(fn (QueryBuilder $proposal) => $proposal->selectRaw('1')
            ->from('proposals as later_p')
            ->whereColumn('later_p.id', 'proposal_locations.proposal_id')
            ->where(fn (QueryBuilder $window) => $window
                ->where(fn (QueryBuilder $row) => $row
                    ->whereNotExists(fn (QueryBuilder $center) => $center->selectRaw('1')->from('proposal_location_centers as later_c0')->whereColumn('later_c0.proposal_location_id', 'proposal_locations.id'))
                    ->whereRaw('coalesce(proposal_locations.joined_on, later_p.actual_date_begin, later_p.planned_date_begin) > ?', [$date]))
                ->orWhereExists(fn (QueryBuilder $center) => $center->selectRaw('1')
                    ->from('proposal_location_centers as later_c')
                    ->whereColumn('later_c.proposal_location_id', 'proposal_locations.id')
                    ->whereRaw('coalesce(later_c.joined_on, later_p.actual_date_begin, later_p.planned_date_begin) > ?', [$date]))));
    }

    /**
     * The rows of the page that may be deleted, read for all of them at
     * once: the batch twin of `DeleteCenter::canDelete()` past its proposal
     * check (the caller passes only unfunded rows the viewer may change). A
     * row may go when its proposal keeps another row and it carries no
     * targets, risks, schedule, report template, tasks or files
     * (`ProposalLocationRows::rowInUseReason()`).
     *
     * @param  Collection<int, ProposalLocation>  $rows
     * @return list<int>
     */
    private function deletableCenterIds(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->modelKeys();
        $proposalIds = array_values(array_unique($rows->pluck('proposal_id')->map(fn (mixed $id): int => (int) $id)->all()));
        $morph = (new ProposalLocation)->getMorphClass();
        $used = fn (\Illuminate\Database\Query\Builder|Builder $query, string $column): array => $query->whereIn($column, $ids)->distinct()->pluck($column)->map(fn (mixed $id): int => (int) $id)->all();

        $rowCounts = ProposalLocation::query()->whereIn('proposal_id', $proposalIds)
            ->groupBy('proposal_id')->selectRaw('proposal_id, count(*) as total')->pluck('total', 'proposal_id');
        $inUse = array_merge(
            $used(PlanIndicator::query(), 'proposal_location_id'),
            $used(Risk::query(), 'proposal_location_id'),
            $used(ActivitySchedule::query(), 'proposal_location_id'),
            $used(DB::table('tasks')->where('source_type', $morph), 'source_id'),
            $used(DB::table('media')->where('mediable_type', $morph), 'mediable_id'),
            $this->rowsWithTemplates($rows, $proposalIds),
        );

        return array_values(array_filter(
            $ids,
            fn (int $id): bool => (int) ($rowCounts[(int) $rows->find($id)?->proposal_id] ?? 0) > 1 && ! in_array($id, $inUse, true),
        ));
    }

    /**
     * The rows covered by a report template of their own proposal (the
     * batch twin of `PlaceBridge::templateIdsOfRow()`).
     *
     * @param  Collection<int, ProposalLocation>  $rows
     * @param  list<int>  $proposalIds
     * @return list<int>
     */
    private function rowsWithTemplates(Collection $rows, array $proposalIds): array
    {
        $templates = ReportTemplate::query()
            ->whereHas('proposals', fn (Builder $proposal) => $proposal->whereIn('proposals.id', $proposalIds))
            ->with(['proposals' => fn ($proposal) => $proposal->select('proposals.id')->whereIn('proposals.id', $proposalIds)])
            ->get(['id', 'city_id', 'program_id', 'city_wide', 'center_id']);

        if ($templates->isEmpty()) {
            return [];
        }

        $bridge = app(PlaceBridge::class);
        $covered = [];

        foreach ($rows as $row) {
            foreach ($bridge->placesOfRow($row) as $place) {
                $match = $templates->first(fn (ReportTemplate $template): bool => self::templateAt($template, $place)
                    && $template->proposals->contains('id', $row->proposal_id));

                if ($match !== null) {
                    $covered[] = (int) $row->id;

                    break;
                }
            }
        }

        return $covered;
    }

    private static function templateAt(ReportTemplate $template, ReportPlace $place): bool
    {
        return (int) $template->city_id === $place->cityId
            && (int) $template->program_id === $place->programId
            && (bool) $template->city_wide === $place->cityWide
            && ($template->center_id === null ? null : (int) $template->center_id) === $place->centerId;
    }

    /**
     * The HR cities, programs and centers each search word names, resolved
     * on the HR side so the register's own query never joins that
     * connection (the risks register does the same).
     *
     * @return array{cities: array<string, list<int>>, programs: array<string, list<int>>, centers: array<string, list<int>>}
     */
    private function searchedCenterIds(): array
    {
        $found = ['cities' => [], 'programs' => [], 'centers' => []];

        if (Like::term($this->search) === '') {
            return $found;
        }

        $ids = fn (Builder $query): array => array_values($query->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        foreach (Like::searchWords($this->search) as $word) {
            $byName = fn (Builder $query) => $query->where(Like::word('name_en', $word))->orWhere(Like::word('name_ar', $word));
            $found['cities'][$word] = $ids(HrCity::query()->where($byName));
            $found['centers'][$word] = $ids(HrCenter::query()->where($byName));
            $found['programs'][$word] = Program::idsMatchingName($word);
        }

        return $found;
    }

    /**
     * "Program · City · HR center(s)", "… · Field work", or "… · Center not
     * set" for a row still waiting for its HR center.
     */
    private function centerName(ProposalLocation $row): string
    {
        $name = $row->label();

        return $row->city_wide || $row->centers->isNotEmpty() ? $name : $name.' · '.__('centers.card.center_not_set');
    }

    /**
     * The day the center stops or stopped: its own date, or, for a row with
     * HR centers, the last of theirs once every one has a date.
     */
    private function stopDateOf(ProposalLocation $row): ?CarbonImmutable
    {
        if ($row->centers->isEmpty()) {
            return $row->stopped_on;
        }

        $stops = $row->centers->map(fn (ProposalLocationCenter $center): ?CarbonImmutable => $center->stopped_on);

        return $stops->contains(null) ? null : $stops->sort()->last();
    }

    /**
     * Whether a stop date is set (passed or still ahead) on the row, or on
     * one of its HR centers: what Run again can clear.
     */
    private function carriesAStop(ProposalLocation $row): bool
    {
        return $row->centers->isEmpty()
            ? $row->stopped_on !== null
            : $row->centers->contains(fn (ProposalLocationCenter $center): bool => $center->stopped_on !== null);
    }

    /**
     * Whether the viewer could change any center at all. Without one of
     * these, no proposal's rows are theirs to change, so the page asks the
     * proposal rules nothing.
     */
    private function mayWriteCenters(User $user): bool
    {
        return $user->can('proposals.update')
            || $user->can('proposals.edit-details')
            || ($user->employee_id !== null && $user->ownedLocationIds() !== []);
    }

    private function centersViewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * @param  list<ProposalStatus>  $statuses
     * @return list<string>
     */
    private static function statusValues(array $statuses): array
    {
        return array_map(fn (ProposalStatus $status): string => $status->value, $statuses);
    }
}
