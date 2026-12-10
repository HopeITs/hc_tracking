<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Programs;

use App\Enums\LocationState;
use App\Enums\MonthlyReportStatus;
use App\Enums\TaskStatus;
use App\Models\DonorProposal;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\TransfersTracking;
use App\Support\LocationPace;
use App\Support\Locations\MonthlyReportsAtRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Livewire\Attributes\Computed;

/**
 * The tracking view of programs/show: one ledger row per center (pace,
 * tasks, last month's report, targets and money), the ranked
 * "needs your attention" list built from it, and the one-word health verdict.
 *
 * Every figure comes from a fixed number of grouped reads, so the center
 * count never adds queries. Report, target and money figures are skipped
 * server-side for viewers without the matching permission.
 *
 * @property int $programId
 * @property-read Program $program  #[Computed] program()
 * @property-read Collection<int, Task> $tasks  #[Computed] tasks()
 * @property-read array<int, array<string, mixed>> $centerLedger  #[Computed] centerLedger()
 * @property-read array<int, array{key: string, tone: string, text: string, label: string, href: string, mine: bool}> $attention  #[Computed] attention()
 * @property-read array{centers: int, active: int, pastDueTasks: int, mine: int, targets: array{total: int, reached: int}|null} $healthFigures  #[Computed] healthFigures()
 *
 * @method int|null taskCenterId(Task $task)
 */
trait TracksProgramHealth
{
    /**
     * Past-due tasks a center carries before that alone flags it. One late
     * chore in a busy center is routine; a pile of them is a signal.
     */
    public const PAST_DUE_TASKS_THRESHOLD = 3;

    /**
     * Whether the viewer may see agreement budgets and transfers: both money
     * permissions, as on the proposal's own money section.
     */
    public function canViewProgramMoney(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can('funding-agreements.view') && $user->can('transfers.view');
    }

    /** Whether a task still waits on someone and its due date has passed. */
    protected function isTaskPastDue(Task $task): bool
    {
        return $task->status !== TaskStatus::Done
            && $task->due_date !== null
            && $task->due_date->lt(CarbonImmutable::today());
    }

    /** The finished month whose monthly reports the page tracks. */
    protected function trackedReportMonth(): CarbonImmutable
    {
        return CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth();
    }

    /**
     * One row per center with everything a tracker checks.
     *
     * @return array<int, array{
     *     center: ProposalLocation,
     *     state: LocationState,
     *     progress: int|null,
     *     elapsed: float|null,
     *     pace: string,
     *     openTasks: int,
     *     pastDueTasks: int,
     *     report: MonthlyReportStatus|null,
     *     reportExpected: bool,
     *     targets: array{total: int, reached: int, percent: float|null}|null,
     *     funding: list<array{currency: string, committed: float, received: float}>|null,
     *     lateTransfers: int,
     *     happenedRisks: int,
     *     needsAttention: bool,
     * }>
     */
    #[Computed]
    public function centerLedger(): array
    {
        $today = CarbonImmutable::today();

        // Y-16 (D-93): the ledger is one line per center of the program. Its
        // state and period are read from facts (spec 2026-12-09 §6.2), so
        // the proposal's status and dates and the owner assignment ride along.
        $centers = ProposalLocation::query()
            ->select(['id', 'proposal_id', 'program_id', 'responsible_employee_id', 'city_id', 'city_wide', 'joined_on', 'stopped_on', 'template_confirmed_at'])
            ->where('program_id', $this->programId)
            ->with(['responsible', 'city', 'centers', 'program:id', 'ownerAssignment', 'proposal:id,slug,name,status,planned_date_begin,planned_date_end,actual_date_begin,actual_date_end,extended_date_end'])
            ->withCount([
                'risks as happened_risks_count' => fn ($query) => $query->where('happened', true),
            ])
            ->get()
            ->sortBy(fn (ProposalLocation $row): string => $row->headline())
            ->values();

        $ids = array_map(intval(...), array_values($centers->modelKeys()));
        $taskCounts = $this->taskCountsByCenter();
        $reports = $this->reportStatusByCenter($centers);
        $targets = $this->targetTotalsByCenter($ids);
        [$funding, $lateTransfers] = $this->fundingByCenter($centers);

        return $centers
            ->map(function (ProposalLocation $center) use ($taskCounts, $reports, $targets, $funding, $lateTransfers, $today): array {
                $progress = null;
                $state = $center->state($today);
                $start = $center->periodStart();
                $end = $center->periodEnd();

                return [
                    'center' => $center,
                    'state' => $state,
                    'progress' => $progress,
                    'elapsed' => LocationPace::elapsed($start, $end, $today),
                    'pace' => LocationPace::rate($state, $start, $end, $progress, $today),
                    'openTasks' => $taskCounts[$center->id]['open'] ?? 0,
                    'pastDueTasks' => $taskCounts[$center->id]['pastDue'] ?? 0,
                    'report' => $reports === null ? null : ($reports[$center->id] ?? null),
                    'reportExpected' => $reports !== null && $state === LocationState::Running,
                    'targets' => $targets === null ? null : ($targets[$center->id] ?? ['total' => 0, 'reached' => 0, 'percent' => null]),
                    'funding' => $funding === null ? null : ($funding[$center->id] ?? []),
                    'lateTransfers' => $lateTransfers[$center->id] ?? 0,
                    'happenedRisks' => (int) $center->getAttribute('happened_risks_count'),
                ];
            })
            ->map(function (array $row): array {
                $row['needsAttention'] = $this->rowNeedsAttention($row);

                return $row;
            })
            ->all();
    }

    /**
     * Whether a ledger row belongs in the "Needs attention" group: behind or
     * past its end date or slipping, a missing monthly report, or a pile of past-due tasks.
     *
     * A late transfer is the donor's delay, shared by every place the
     * agreement funds and not something the delivery team can act on, so it
     * stays in the attention list for finance and does not flag the card.
     *
     * @param  array<string, mixed>  $row
     */
    protected function rowNeedsAttention(array $row): bool
    {
        return in_array($row['pace'], [...LocationPace::CRITICAL, ...LocationPace::WARNING], true)
            || ($row['reportExpected'] && $row['report'] === null)
            || $row['pastDueTasks'] >= self::PAST_DUE_TASKS_THRESHOLD;
    }

    /**
     * Open and past-due task counts per place, from the already loaded Tasks
     * tab collection. Program-direct tasks count under key 0.
     *
     * @return array<int, array{open: int, pastDue: int}>
     */
    protected function taskCountsByCenter(): array
    {
        $counts = [];

        foreach ($this->tasks as $task) {
            if ($task->status === TaskStatus::Done) {
                continue;
            }

            $key = $this->taskCenterId($task) ?? 0;
            $counts[$key] ??= ['open' => 0, 'pastDue' => 0];
            $counts[$key]['open']++;

            if ($this->isTaskPastDue($task)) {
                $counts[$key]['pastDue']++;
            }
        }

        return $counts;
    }

    /**
     * Last finished month's monthly report status per place, or null when the
     * viewer may not see reports.
     *
     * A report belongs to a template, and a template reaches a row by its
     * place (Y-16): MonthlyReportsAtRows is that one match.
     *
     * @param  SupportCollection<int, ProposalLocation>  $rows
     * @return array<int, MonthlyReportStatus>|null
     */
    protected function reportStatusByCenter(SupportCollection $rows): ?array
    {
        if (auth()->user()?->can('reports.view') !== true) {
            return null;
        }

        $month = $this->trackedReportMonth()->toDateString();
        $statuses = [];

        foreach (app(MonthlyReportsAtRows::class)->reportsByRow($rows, ['id', 'report_template_id', 'period', 'status']) as $rowId => $reports) {
            $report = $reports->first(fn (MonthlyReport $report): bool => $report->period->toDateString() === $month);

            if ($report !== null) {
                $statuses[$rowId] = $report->status;
            }
        }

        return $statuses;
    }

    /**
     * Targets attributed to each place and how many are reached, by the
     * shared achievedValueSql() rule. Null when the viewer may not see targets.
     *
     * @param  list<int>  $locationIds
     * @return array<int, array{total: int, reached: int, percent: float|null}>|null
     */
    protected function targetTotalsByCenter(array $locationIds): ?array
    {
        if (auth()->user()?->can('targets.view') !== true) {
            return null;
        }

        return PlanIndicator::query()
            ->whereIn('plan_indicators.proposal_location_id', $locationIds)
            ->select(['plan_indicators.proposal_location_id', 'plan_indicators.target'])
            ->selectRaw(PlanIndicator::achievedValueSql().' as achieved')
            ->toBase()
            ->get()
            ->groupBy('proposal_location_id')
            ->map(function ($rows): array {
                $rated = $rows->filter(fn ($row): bool => (float) $row->target > 0);

                return [
                    'total' => $rows->count(),
                    'reached' => $rated->filter(fn ($row): bool => (float) $row->achieved >= (float) $row->target)->count(),
                    'percent' => $rated->isEmpty() ? null : round($rated->avg(fn ($row): float => min(100, (float) $row->achieved / (float) $row->target * 100)), 1),
                ];
            })
            ->all();
    }

    /**
     * Committed and received money per place per currency, plus each place's
     * late tranches. Money is null (and no money is read) for a viewer
     * without both money permissions.
     *
     * An agreement that funds several places counts in full on each of their
     * rows; the program total in {@see programFunding()} counts it once.
     *
     * @param  SupportCollection<int, ProposalLocation>  $rows
     * @return array{0: array<int, list<array{currency: string, committed: float, received: float}>>|null, 1: array<int, int>}
     */
    protected function fundingByCenter(SupportCollection $rows): array
    {
        if (! $this->canViewProgramMoney() || $rows->isEmpty()) {
            return [null, []];
        }

        $agreements = $this->programAgreements($rows);
        $funding = [];
        $late = [];

        foreach ($agreements as $agreement) {
            foreach ($agreement['centerIds'] as $centerId) {
                $currency = $agreement['currency'];
                $funding[$centerId][$currency] ??= ['currency' => $currency, 'committed' => 0.0, 'received' => 0.0];
                $funding[$centerId][$currency]['committed'] += $agreement['committed'];
                $funding[$centerId][$currency]['received'] += $agreement['received'];
                $late[$centerId] = ($late[$centerId] ?? 0) + $agreement['lateTranches'];
            }
        }

        return [array_map(fn (array $rows): array => array_values($rows), $funding), $late];
    }

    /**
     * Every agreement signed against a proposal funding one of these places,
     * carrying the row ids it covers, net money received and its late
     * tranches. A row is of exactly one proposal (D-93), so the link is the
     * row's own `proposal_id` and no `project_proposal` read is needed.
     *
     * @param  SupportCollection<int, ProposalLocation>  $rows
     * @return list<array{id: int, currency: string, committed: float, received: float, lateTranches: int, centerIds: list<int>}>
     */
    protected function programAgreements(SupportCollection $rows): array
    {
        $links = $rows
            ->filter(fn (ProposalLocation $row): bool => $row->proposal_id !== null)
            ->map(fn (ProposalLocation $row): object => (object) ['center_id' => $row->id, 'proposal_id' => $row->proposal_id])
            ->groupBy('proposal_id');

        if ($links->isEmpty()) {
            return [];
        }

        return array_values(DonorProposal::query()
            ->select(['id', 'proposal_id', 'currency', 'budget'])
            ->whereIn('proposal_id', $links->keys())
            ->with('transfers:id,donor_proposal_id,ar_status,transfer_date,scheduled_date,net_amount_received')
            ->get()
            ->map(fn (DonorProposal $agreement): array => [
                'id' => $agreement->id,
                'currency' => $agreement->currency->value,
                'committed' => (float) $agreement->budget,
                'received' => (float) $agreement->transfers->sum(fn (TransfersTracking $transfer): float => (float) $transfer->net_amount_received),
                'lateTranches' => $agreement->transfers->filter(fn (TransfersTracking $transfer): bool => $transfer->state() === 'late')->count(),
                'centerIds' => array_values(array_unique(array_map(intval(...), $links->get($agreement->proposal_id)?->pluck('center_id')->all() ?? []))),
            ])
            ->all());
    }

    /**
     * Committed and received across the program per currency, each agreement
     * counted once. Null without money permissions.
     *
     * @return list<array{currency: string, committed: float, received: float}>|null
     */
    #[Computed]
    public function programFunding(): ?array
    {
        if (! $this->canViewProgramMoney()) {
            return null;
        }

        $rows = collect(array_map(fn (array $row): ProposalLocation => $row['center'], $this->centerLedger));

        return array_values(collect($this->programAgreements($rows))
            ->groupBy('currency')
            ->map(fn ($group, string $currency): array => [
                'currency' => $currency,
                'committed' => (float) $group->sum('committed'),
                'received' => (float) $group->sum('received'),
            ])
            ->all());
    }

    /**
     * Program-wide totals for the header figures.
     *
     * @return array{centers: int, active: int, pastDueTasks: int, mine: int, targets: array{total: int, reached: int}|null}
     */
    #[Computed]
    public function healthFigures(): array
    {
        $ledger = collect($this->centerLedger);
        $employeeId = auth()->user()?->employee_id;
        $mine = $employeeId === null ? 0 : $this->tasks
            ->filter(fn (Task $task): bool => $this->isTaskPastDue($task) && $task->taskAssignees->contains(fn (TaskAssignee $assignee): bool => (int) $assignee->employee_id === (int) $employeeId))
            ->count();
        $canViewTargets = auth()->user()?->can('targets.view') === true;

        return [
            'centers' => $ledger->count(),
            'active' => $ledger->filter(fn (array $row): bool => $row['state'] === LocationState::Running)->count(),
            'pastDueTasks' => $this->tasks->filter(fn (Task $task): bool => $this->isTaskPastDue($task))->count(),
            'mine' => $mine,
            // Y-16 (D-44): the headline counts the **program's** targets, not
            // the sum of its places'. An annual-plan target carries a place
            // program but no row, so summing the ledger would drop it.
            'targets' => $canViewTargets ? $this->programTargetTotals() : null,
        ];
    }

    /**
     * Targets committed for this program's work, and how many are reached:
     * every target whose place is in this program (`plan_indicators.program_id`),
     * which is both the places' targets and the annual plan's (D-44).
     *
     * @return array{total: int, reached: int}
     */
    protected function programTargetTotals(): array
    {
        $row = PlanIndicator::query()
            ->where('plan_indicators.program_id', $this->programId)
            ->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when plan_indicators.target > 0 and '.PlanIndicator::achievedValueSql().' >= plan_indicators.target then 1 else 0 end) as reached')
            ->first();

        return ['total' => (int) ($row->total ?? 0), 'reached' => (int) ($row->reached ?? 0)];
    }

    /**
     * The ranked "needs your attention" list: alarms before warnings, and
     * within each, what is the viewer's own first. Each item is one plain
     * sentence and one link to the place where it gets fixed.
     *
     * @return array<int, array{key: string, tone: string, text: string, label: string, href: string, mine: bool}>
     */
    #[Computed]
    public function attention(): array
    {
        $items = [];
        $ledger = collect($this->centerLedger);
        $figures = $this->healthFigures;
        $tasksTab = route('programs.show', ['program' => $this->program, 'tab' => 'tasks']);
        $month = $this->trackedReportMonth();

        if ($figures['mine'] > 0) {
            $items[] = ['key' => 'my_tasks', 'tone' => 'critical', 'mine' => true, 'href' => $tasksTab, 'label' => __('programs.attention_open_tasks'),
                'text' => trans_choice('programs.attention_my_tasks_past_due', $figures['mine'], ['count' => $figures['mine']])];
        }

        $othersPastDue = $figures['pastDueTasks'] - $figures['mine'];
        if ($othersPastDue > 0) {
            $items[] = ['key' => 'tasks', 'tone' => 'critical', 'mine' => false, 'href' => $tasksTab, 'label' => __('programs.attention_open_tasks'),
                'text' => trans_choice($figures['mine'] > 0 ? 'programs.attention_other_tasks_past_due' : 'programs.attention_tasks_past_due', $othersPastDue, ['count' => $othersPastDue])];
        }

        foreach ($ledger as $row) {
            $center = $row['center'];
            $centerHref = $center->url();
            $isMine = auth()->user()?->employee_id !== null && (int) $center->responsible_employee_id === (int) auth()->user()->employee_id;

            if ($row['pace'] === 'past_end') {
                $items[] = ['key' => 'past_end', 'tone' => 'critical', 'mine' => $isMine, 'href' => $centerHref, 'label' => __('programs.attention_open_project'),
                    'text' => __('programs.attention_past_end', ['center' => $center->headline()])];
            } elseif ($row['pace'] === 'behind') {
                $items[] = ['key' => 'behind', 'tone' => 'critical', 'mine' => $isMine, 'href' => $centerHref, 'label' => __('programs.attention_open_project'),
                    'text' => __('programs.attention_behind', ['center' => $center->headline(), 'progress' => $row['progress'], 'expected' => (int) round((float) $row['elapsed'])])];
            } elseif ($row['pace'] === 'slipping') {
                $items[] = ['key' => 'slipping', 'tone' => 'warn', 'mine' => $isMine, 'href' => $centerHref, 'label' => __('programs.attention_open_project'),
                    'text' => __('programs.attention_slipping', ['center' => $center->headline()])];
            }

            if ($row['lateTransfers'] > 0) {
                $items[] = ['key' => 'transfers', 'tone' => 'warn', 'mine' => false, 'href' => route('transfers.index', ['stage' => 'late', 'search' => $center->headline()]), 'label' => __('programs.attention_open_transfers'),
                    'text' => trans_choice('programs.attention_late_transfers', $row['lateTransfers'], ['count' => $row['lateTransfers'], 'center' => $center->headline()])];
            }
        }

        $missing = $ledger->filter(fn (array $row): bool => $row['reportExpected'] && $row['report'] === null)->count();
        if ($missing > 0) {
            $items[] = ['key' => 'reports_missing', 'tone' => 'warn', 'mine' => false, 'href' => route('active-reports.index', ['kind' => 'monthly', 'program' => $this->programId, 'from' => $month->format('Y-m'), 'to' => $month->format('Y-m')]), 'label' => __('programs.attention_open_reports'),
                'text' => trans_choice('programs.attention_reports_missing', $missing, ['count' => $missing, 'month' => $month->translatedFormat('F')])];
        }

        $awaiting = $ledger->filter(fn (array $row): bool => $row['report'] === MonthlyReportStatus::Submitted)->count();
        if ($awaiting > 0 && auth()->user()?->can('reports.approve') === true) {
            $items[] = ['key' => 'reports_validate', 'tone' => 'warn', 'mine' => true, 'href' => route('active-reports.index', ['kind' => 'monthly', 'program' => $this->programId, 'from' => $month->format('Y-m'), 'to' => $month->format('Y-m'), 'show' => 'wait']), 'label' => __('programs.attention_validate_reports'),
                'text' => trans_choice('programs.attention_reports_to_validate', $awaiting, ['count' => $awaiting, 'month' => $month->translatedFormat('F')])];
        }

        $happened = (int) $ledger->sum('happenedRisks');
        if ($happened > 0) {
            $items[] = ['key' => 'risks', 'tone' => 'warn', 'mine' => false, 'href' => route('risks.index', ['materialisedOnly' => 1]), 'label' => __('programs.attention_open_risks'),
                'text' => trans_choice('programs.attention_risks_happened', $happened, ['count' => $happened])];
        }

        return collect($items)
            ->sortBy(fn (array $item): array => [$item['tone'] === 'critical' ? 0 : 1, $item['mine'] ? 0 : 1])
            ->values()
            ->all();
    }

    /**
     * The one-word read on the program: at_risk with any alarm, attention
     * with only warnings, on_track otherwise; null with no center to judge.
     */
    #[Computed]
    public function healthVerdict(): ?string
    {
        if ($this->centerLedger === []) {
            return null;
        }

        $tones = array_column($this->attention, 'tone');

        return match (true) {
            in_array('critical', $tones, true) => 'at_risk',
            $tones !== [] => 'attention',
            default => 'on_track',
        };
    }
}
