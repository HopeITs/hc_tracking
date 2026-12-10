<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Enums\ResultType;
use App\Enums\TaskStatus;
use App\Models\ActivitySchedule;
use App\Models\DonorReport;
use App\Models\Proposal;
use App\Models\Result;
use App\Models\Task;
use App\Models\TransfersTracking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The row helpers the x-ui.gantt engine's payloads share: a proposal's plan,
 * a task and its subtasks, and the donor obligations (transfers and reports)
 * of the centers a grant funds. The per-center chart that once used them
 * (with its baselines and links) went with the center's own page.
 *
 * Every row is plain data — the engine never queries — and summary rows carry
 * a span rolled up from their children so a parent always covers its work.
 *
 * @phpstan-type GanttRow array{
 *     id: string,
 *     parent: string|null,
 *     depth: int,
 *     kind: string,
 *     wbs: string,
 *     name: string,
 *     start: string|null,
 *     end: string|null,
 *     actualStart: string|null,
 *     actualEnd: string|null,
 *     progress: int,
 *     status: string|null,
 *     statusLabel: string|null,
 *     tone: string,
 *     owner: string|null,
 *     ownerAvatar: string|null,
 *     summary: bool,
 *     diamond: bool,
 *     url: string|null,
 *     money: string|null,
 *     editable: bool,
 *     progressEditable: bool,
 *     float?: int|null,
 *     critical?: bool,
 *     predecessors?: string,
 *     baselineStart?: string|null,
 *     baselineEnd?: string|null,
 *     series?: int|null
 * }
 */
trait BuildsLocationGantt
{
    /**
     * A proposal's plan as one read-only group: the tasks raised on the
     * proposal itself and its logframe activities across their scheduled
     * months (planned weeks named beside them).
     *
     * Rows carry a `plan-` id prefix and are never editable: the plan moves
     * only through the plan window (SaveDepartmentTask).
     *
     * @param  Collection<int, GanttRow>  $rows
     */
    private function pushProposalPlanRows(Proposal $proposal, Collection $rows, ?int $series = null): void
    {
        $tasks = $proposal->planTasks()
            ->select(['id', 'slug', 'parent_task_id', 'source_type', 'source_id', 'title', 'status', 'start_date', 'due_date', 'completed_date', 'progress_percentage'])
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        $activities = $this->planActivities($proposal);

        if ($tasks->isEmpty() && $activities === []) {
            return;
        }

        $groupIndex = count($rows->where('depth', 0)) + 1;
        $groupAt = $rows->count();
        $groupId = 'plan-'.$proposal->id;
        $rows->push($this->ganttGroupRow($groupId, (string) $groupIndex, $proposal->name));

        $subtasksByParent = $tasks->whereNotNull('parent_task_id')->toBase()->groupBy('parent_task_id');

        $index = 0;
        foreach ($tasks->where('source_type', 'proposal')->whereNull('parent_task_id')->values() as $task) {
            $this->pushTaskBranch($task, $subtasksByParent, $groupId, 1, $groupIndex.'.'.(++$index), $rows, 'plan-', false);
        }

        foreach ($activities as $activity) {
            $rows->push($this->ganttRow(
                id: 'plan-activity-'.$activity['id'],
                parent: $groupId,
                depth: 1,
                kind: 'activity',
                wbs: $groupIndex.'.'.(++$index),
                name: $activity['name'],
                start: $activity['start'],
                end: $activity['end'],
                statusLabel: $activity['kind'],
                owner: $activity['weeks'],
            ));
        }

        $this->rollUp($rows, $groupAt);

        if ($series !== null) {
            for ($at = $groupAt; $at < $rows->count(); $at++) {
                $rows->put($at, [...$rows->get($at), 'series' => $series]);
            }
        }
    }

    /**
     * The proposal's logframe activities that have a calendar, each spanning
     * its first to its last scheduled month, on the proposal's own calendar.
     *
     * @return list<array{id: int, name: string, start: CarbonImmutable, end: CarbonImmutable, kind: string|null, weeks: string|null}>
     */
    private function planActivities(Proposal $proposal): array
    {
        $activities = Result::query()
            ->select(['id', 'statement', 'activity_kind'])
            ->where('proposal_id', $proposal->id)
            ->where('type', ResultType::Activity->value)
            ->orderBy('id')
            ->get();

        if ($activities->isEmpty()) {
            return [];
        }

        $schedules = ActivitySchedule::query()
            ->select(['id', 'result_id', 'proposal_location_id', 'month', 'weeks'])
            ->whereIn('result_id', $activities->modelKeys())
            ->whereNull('proposal_location_id')
            ->get()
            ->groupBy('result_id');

        $planned = [];

        foreach ($activities as $activity) {
            /** @var Result $activity */
            $calendar = ActivitySchedule::effectiveOf($schedules->get($activity->id) ?? collect(), null);

            if ($calendar === []) {
                continue;
            }

            $months = array_keys($calendar);
            $hasWeeks = array_filter($calendar, fn (?array $weeks): bool => $weeks !== null) !== [];

            $planned[] = [
                'id' => $activity->id,
                'name' => $activity->statement,
                'start' => CarbonImmutable::parse($months[0].'-01')->startOfMonth(),
                'end' => CarbonImmutable::parse($months[count($months) - 1].'-01')->endOfMonth()->startOfDay(),
                'kind' => $activity->activity_kind?->label(),
                'weeks' => $hasWeeks ? ActivitySchedule::summaryOf($calendar) : null,
            ];
        }

        return $planned;
    }

    /**
     * @param  Collection<int|string, Collection<int, Task>>  $subtasksByParent
     * @param  Collection<int, GanttRow>  $rows
     */
    private function pushTaskBranch(Task $task, Collection $subtasksByParent, string $parentRowId, int $depth, string $wbs, Collection $rows, string $rowPrefix = '', bool $editable = true): void
    {
        $at = $rows->count();
        $subtasks = $subtasksByParent->get($task->id) ?? collect();
        $start = $task->start_date ?? $task->due_date;

        $rows->push($this->ganttRow(
            id: $rowPrefix.'task-'.$task->id,
            parent: $parentRowId,
            depth: $depth,
            kind: 'task',
            wbs: $wbs,
            name: $task->title,
            start: $start,
            end: $task->due_date ?? $start,
            actualStart: null,
            actualEnd: $task->completed_date,
            progress: $task->status === TaskStatus::Done ? 100 : (int) $task->progress_percentage,
            status: $task->status->value,
            statusLabel: $task->status->label(),
            tone: $this->taskTone($task),
            summary: $subtasks->isNotEmpty(),
            url: route('tasks.show', $task),
            editable: $editable,
        ));

        foreach ($subtasks->values() as $index => $subtask) {
            $this->pushTaskBranch($subtask, $subtasksByParent, $rowPrefix.'task-'.$task->id, $depth + 1, $wbs.'.'.($index + 1), $rows, $rowPrefix, $editable);
        }

        if ($subtasks->isNotEmpty()) {
            $this->rollUp($rows, $at, keepProgress: $task->status === TaskStatus::Done);
        }
    }

    /**
     * Transfers and donor reports of every agreement funding these centers,
     * each drawn as a diamond on its due or scheduled date.
     *
     * Pass a donor proposal id to narrow the rows to that one agreement, or a
     * list of proposal ids for every agreement signed against them. When a
     * $relations collection is given, each row is tied to its proposal
     * ('pays' for a transfer, 'reports' for a donor report) so the timeline
     * can trace the money back to the work it funds.
     *
     * Transfers need transfers.view and donor reports need
     * funding-agreements.view: a viewer holding neither gets no obligations
     * group and no query runs, since both carry amounts and agreement data.
     *
     * @param  int|list<int>  $source
     * @param  Collection<int, GanttRow>  $rows
     * @param  Collection<int, array{from: string, to: string, type: string}>|null  $relations
     */
    private function pushObligationRows(int|array $source, Collection $rows, ?Collection $relations = null): void
    {
        $canSeeTransfers = $this->ganttViewerCan('transfers.view');
        $canSeeReports = $this->ganttViewerCan('funding-agreements.view');

        if ((! $canSeeTransfers && ! $canSeeReports) || $source === []) {
            return;
        }

        $scope = match (true) {
            is_array($source) => fn ($query) => $query->whereIn('proposal_id', $source),
            default => fn ($query) => $query->whereKey($source),
        };

        $transfers = ! $canSeeTransfers ? collect() : TransfersTracking::query()
            ->whereHas('donorProposal', $scope)
            ->with('donorProposal.donor:id,name')
            ->get()
            ->filter(fn (TransfersTracking $transfer): bool => ($transfer->scheduled_date ?? $transfer->transfer_date) !== null);

        $reports = ! $canSeeReports ? collect() : DonorReport::query()
            ->whereHas('donorProposal', $scope)
            ->with('donorProposal.donor:id,name')
            ->get();

        if ($transfers->isEmpty() && $reports->isEmpty()) {
            return;
        }

        $groupIndex = count($rows->where('depth', 0)) + 1;
        $groupAt = $rows->count();
        $rows->push($this->ganttGroupRow('obligations', (string) $groupIndex, __('gantt.donor_obligations')));

        $entries = collect();

        foreach ($transfers as $transfer) {
            /** @var TransfersTracking $transfer */
            $state = $transfer->state();
            $date = $transfer->scheduled_date ?? $transfer->transfer_date;

            $entries->push(['date' => $date, 'row' => fn (string $wbs): array => $this->ganttRow(
                id: 'transfer-'.$transfer->id,
                parent: 'obligations',
                depth: 1,
                kind: 'transfer',
                wbs: $wbs,
                name: __('gantt.transfer_from', ['donor' => $transfer->donorProposal->donor->name ?? '—']),
                start: $date,
                end: $date,
                actualStart: null,
                actualEnd: $transfer->receive_date,
                progress: $state === 'received' ? 100 : 0,
                status: $state,
                statusLabel: match ($state) {
                    'received' => __('gantt.transfer_state.received'),
                    'failed' => __('gantt.transfer_state.failed'),
                    'transit' => __('gantt.transfer_state.transit'),
                    'late' => __('gantt.transfer_state.late'),
                    default => __('gantt.transfer_state.upcoming'),
                },
                tone: match ($state) {
                    'received' => 'good',
                    'late', 'failed' => 'critical',
                    'transit' => 'warn',
                    default => 'funding',
                },
                diamond: true,
                url: route('transfers.index'),
                money: $this->ganttMoney([[$transfer->payment_amount, $transfer->amount_transfered_currency->value]]),
            )]);

            $relations?->push(['from' => 'transfer-'.$transfer->id, 'to' => 'proposal-'.$transfer->donorProposal?->proposal_id, 'type' => 'pays']);
        }

        foreach ($reports as $report) {
            /** @var DonorReport $report */
            $reportState = $report->isSubmitted() ? 'submitted' : ($report->isOverdue() ? 'overdue' : 'due');
            $reportLabel = match ($reportState) {
                'submitted' => __('gantt.report_state.submitted'),
                'overdue' => __('gantt.report_state.overdue'),
                default => __('gantt.report_state.due'),
            };

            $entries->push(['date' => $report->due_on, 'row' => fn (string $wbs): array => $this->ganttRow(
                id: 'report-'.$report->id,
                parent: 'obligations',
                depth: 1,
                kind: 'report',
                wbs: $wbs,
                name: $report->title,
                start: $report->due_on,
                end: $report->due_on,
                actualStart: null,
                actualEnd: $report->submitted_on,
                progress: $report->isSubmitted() ? 100 : 0,
                status: $reportState,
                statusLabel: $reportLabel,
                tone: $report->isSubmitted() ? 'good' : ($report->isOverdue() ? 'critical' : 'neutral'),
                owner: $report->donorProposal?->donor?->name,
                diamond: true,
                url: $report->donorProposal === null ? null : route('funding-agreements.show', $report->donorProposal),
            )]);

            $relations?->push(['from' => 'report-'.$report->id, 'to' => 'proposal-'.$report->donorProposal?->proposal_id, 'type' => 'reports']);
        }

        foreach ($entries->sortBy(fn (array $entry): int => $entry['date']->getTimestamp())->values() as $index => $entry) {
            $rows->push(($entry['row'])($groupIndex.'.'.($index + 1)));
        }

        $this->rollUp($rows, $groupAt);
    }

    /**
     * Widen the row at $at to cover every descendant pushed after it, and
     * give it the duration-weighted progress of its direct children.
     *
     * @param  Collection<int, GanttRow>  $rows
     */
    private function rollUp(Collection $rows, int $at, bool $keepProgress = false): void
    {
        $parent = $rows->get($at);
        $descendants = $rows->slice($at + 1)->takeWhile(fn (array $row): bool => $row['depth'] > $parent['depth']);
        $children = $descendants->where('depth', $parent['depth'] + 1);

        $starts = $descendants->pluck('start')->push($parent['start'])->filter();
        $ends = $descendants->pluck('end')->push($parent['end'])->filter();

        $weight = 0;
        $done = 0;
        foreach ($children as $child) {
            if ($child['start'] === null || $child['end'] === null) {
                continue;
            }
            $days = CarbonImmutable::parse($child['start'])->diffInDays(CarbonImmutable::parse($child['end'])) + 1;
            $weight += $days;
            $done += $days * $child['progress'];
        }

        $parent['start'] = $starts->min();
        $parent['end'] = $ends->max();
        $parent['summary'] = true;
        $parent['diamond'] = false;
        $parent['progressEditable'] = false;
        if (! $keepProgress && $weight > 0) {
            $parent['progress'] = (int) round($done / $weight);
        }

        $rows->put($at, $parent);
    }

    /**
     * An empty row list for the push*Rows() builders to fill.
     *
     * @return Collection<int, GanttRow>
     */
    private function newGanttRows(): Collection
    {
        return new Collection;
    }

    /**
     * @return GanttRow
     */
    private function ganttGroupRow(string $id, string $wbs, string $name): array
    {
        return $this->ganttRow(id: $id, parent: null, depth: 0, kind: 'group', wbs: $wbs, name: $name, start: null, end: null, tone: 'neutral', summary: true);
    }

    /**
     * @return GanttRow
     */
    private function ganttRow(
        string $id,
        ?string $parent,
        int $depth,
        string $kind,
        string $wbs,
        string $name,
        ?CarbonImmutable $start,
        ?CarbonImmutable $end,
        ?CarbonImmutable $actualStart = null,
        ?CarbonImmutable $actualEnd = null,
        int $progress = 0,
        ?string $status = null,
        ?string $statusLabel = null,
        string $tone = 'neutral',
        ?string $owner = null,
        ?string $ownerAvatar = null,
        bool $summary = false,
        bool $diamond = false,
        ?string $url = null,
        bool $editable = false,
        ?string $money = null,
    ): array {
        if ($start !== null && $end !== null && $end->lt($start)) {
            $end = $start;
        }

        return [
            'id' => $id,
            'parent' => $parent,
            'depth' => $depth,
            'kind' => $kind,
            'wbs' => $wbs,
            'name' => $name,
            'start' => $start?->toDateString(),
            'end' => $end?->toDateString(),
            'actualStart' => $actualStart?->toDateString(),
            'actualEnd' => $actualEnd?->toDateString(),
            'progress' => max(0, min(100, $progress)),
            'status' => $status,
            'statusLabel' => $statusLabel,
            'tone' => $tone,
            'owner' => $owner,
            'ownerAvatar' => $ownerAvatar,
            'summary' => $summary,
            'diamond' => $diamond,
            'url' => $url,
            'money' => $money,
            'editable' => $editable,
            'progressEditable' => $editable && $kind === 'task' && ! $summary,
        ];
    }

    /**
     * Whether the signed-in viewer holds a permission, for rows that carry
     * money or link to a page the viewer may not be allowed to open.
     */
    private function ganttViewerCan(string $permission): bool
    {
        return auth()->user()?->can($permission) ?? false;
    }

    /**
     * Amounts as "12,500 USD · 3,000 EUR", one figure per currency — USD, EUR
     * and SYP are never converted or added together.
     *
     * @param  iterable<array{0: string|float|int|null, 1: string|null}>  $amounts  [amount, currency] pairs
     */
    private function ganttMoney(iterable $amounts): ?string
    {
        $totals = [];

        foreach ($amounts as [$amount, $currency]) {
            if ($amount === null || $currency === null || $currency === '') {
                continue;
            }

            $totals[$currency] = ($totals[$currency] ?? 0) + (float) $amount;
        }

        if ($totals === []) {
            return null;
        }

        return collect($totals)
            ->map(fn (float $total, string $currency): string => number_format($total, fmod($total, 1.0) === 0.0 ? 0 : 2).' '.$currency)
            ->implode(' · ');
    }

    private function taskTone(Task $task): string
    {
        return match (true) {
            $task->status === TaskStatus::Done => 'good',
            $task->due_date !== null && $task->due_date->isPast() => 'critical',
            $task->status === TaskStatus::InProgress, $task->status === TaskStatus::UnderReview => 'warn',
            default => 'neutral',
        };
    }
}
