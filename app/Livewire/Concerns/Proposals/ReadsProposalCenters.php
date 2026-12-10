<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Proposals;

use App\Enums\AssignmentStatus;
use App\Enums\LocationState;
use App\Enums\TaskStatus;
use App\Models\HrCenter;
use App\Models\HrEmployee;
use App\Models\Media;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\Risk;
use App\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;

/**
 * The cards of the Centers section on proposals/show (spec 2026-12-09
 * §6.3): one card per center (city × program), its HR centers as lines
 * inside it, one state word from `LocationState`, the responsible and their
 * answer, beneficiaries, working week, sectors, and the counts of its work.
 *
 * Every figure is read from what the page already holds — the places, their
 * tasks (with the task visibility rules), targets and files — plus one
 * read each for sectors and responsible names, so the query count stays flat
 * however many centers a proposal has. Running centers come first, waiting
 * ones next, stopped and ended ones last.
 *
 * Used by proposals/show only.
 *
 * @property int $proposalId
 * @property-read Proposal $proposal  #[Computed] proposal()
 * @property-read Collection<int, ProposalLocation> $places  #[Computed] places()
 * @property-read Collection<int, Task> $tasks  #[Computed] tasks()
 * @property-read Collection<int, PlanIndicator> $targets  #[Computed] targets()
 * @property-read Collection<int, Media> $centerFiles  #[Computed] centerFiles()
 * @property-read list<array<string, mixed>> $centerCards  #[Computed] centerCards()
 */
trait ReadsProposalCenters
{
    /**
     * @return list<array{id: int, row: ProposalLocation, name: string, state: LocationState, responsible: string|null, answer: string|null, beneficiaries: int|null, split: array{men: int, women: int, boys: int, girls: int}|null, week: string, sectors: list<string>, fieldWork: bool, lines: list<array{centerId: int, name: string, inactive: bool, joinedOn: CarbonImmutable|null, stoppedOn: CarbonImmutable|null, reason: string|null, stopped: bool}>, joinedOn: CarbonImmutable|null, stoppedOn: CarbonImmutable|null, reason: string|null, stopped: bool, tasks: \Illuminate\Support\Collection<int, Task>, openTasks: int, files: int, risks: int, targets: int, reports: int, canEdit: bool, canStop: bool, canUnblock: bool}>
     */
    #[Computed]
    public function centerCards(): array
    {
        $rows = $this->places;

        if ($rows->isEmpty()) {
            return [];
        }

        $rows->load(['sectors' => fn ($query) => $query->ordered()]);
        $rows->loadMissing('ownerAssignment');

        $today = CarbonImmutable::today();
        $user = auth()->user();
        $employees = HrEmployee::query()
            ->whereKey($rows->pluck('responsible_employee_id')->filter()->unique()->values()->all())
            ->get(HrEmployee::NameColumns)
            ->keyBy('id');
        $tasksByRow = $this->tasks
            ->filter(fn (Task $task): bool => $task->source_type === 'proposal_location')
            ->groupBy('source_id');
        $targetsByRow = $this->targets->groupBy('proposal_location_id');
        $filesByRow = $this->centerFiles->countBy('mediable_id');
        $funded = $this->proposal->status->isApprovedByDonor();

        $cards = $rows->map(function (ProposalLocation $row) use ($today, $user, $employees, $tasksByRow, $targetsByRow, $filesByRow, $funded): array {
            $state = $row->state($today);
            $tasks = $tasksByRow->get($row->id, collect())->values();
            $targets = $targetsByRow->get($row->id, collect());
            $assignment = $row->ownerAssignment;
            $parts = [$row->target_men, $row->target_women, $row->target_boys, $row->target_girls];

            return [
                'id' => $row->id,
                'row' => $row,
                'name' => $this->centerCardName($row),
                'state' => $state,
                'responsible' => $row->responsible_employee_id === null ? null : ($employees->get($row->responsible_employee_id)?->name ?? '#'.$row->responsible_employee_id),
                'answer' => match ($assignment?->status) {
                    AssignmentStatus::Acknowledged => 'accepted',
                    AssignmentStatus::Rejected => 'declined',
                    default => $row->responsible_employee_id === null ? null : 'pending',
                },
                'beneficiaries' => $row->target_beneficiaries,
                'split' => in_array(null, $parts, true) ? null : ['men' => (int) $parts[0], 'women' => (int) $parts[1], 'boys' => (int) $parts[2], 'girls' => (int) $parts[3]],
                'week' => self::workingWeekLabel($row->working_days),
                'sectors' => array_values($row->sectors->map->localizedName()->all()),
                'fieldWork' => (bool) $row->city_wide,
                'lines' => array_values($row->centers->map(fn (ProposalLocationCenter $center): array => [
                    'centerId' => $center->center_id,
                    'name' => HrCenter::remembered($center->center_id)->name ?? '#'.$center->center_id,
                    'inactive' => HrCenter::remembered($center->center_id)?->is_active === false,
                    'joinedOn' => $center->joined_on,
                    'stoppedOn' => $center->stopped_on,
                    'reason' => $center->stopped_reason,
                    'stopped' => $center->hasStopped($today),
                ])->all()),
                'joinedOn' => $row->joined_on,
                'stoppedOn' => $row->stopped_on,
                'reason' => $row->stopped_reason,
                'stopped' => $row->centers->isEmpty() && $row->hasStopped($today),
                'tasks' => $tasks,
                'openTasks' => $tasks->filter(fn (Task $task): bool => $task->status !== TaskStatus::Done)->count(),
                'files' => (int) ($filesByRow[$row->id] ?? 0),
                'risks' => (int) $row->getAttribute('risks_count'),
                'targets' => $targets->count(),
                'reports' => (int) $targets->sum(fn (PlanIndicator $target): int => $target->reports->count()),
                'canEdit' => $user !== null && Gate::forUser($user)->allows('update', $row),
                'canStop' => $funded && $user !== null && Gate::forUser($user)->allows('stop', $row),
                'canUnblock' => $assignment !== null && $user !== null && Gate::forUser($user)->allows('unblock', $assignment),
            ];
        });

        return array_values($cards
            ->sortBy(fn (array $card): array => [self::centerCardOrder($card['state']), $card['row']->sort, $card['id']])
            ->all());
    }

    /**
     * Whether the viewer may open the risk register, where a card's risk
     * count leads (filtered to that center).
     */
    #[Computed]
    public function canOpenRiskRegister(): bool
    {
        return auth()->user()?->can('viewAny', Risk::class) === true;
    }

    /**
     * "City · Program", or "City · Program · Field work" for field work.
     */
    private function centerCardName(ProposalLocation $row): string
    {
        $name = ($row->city->name ?? __('common.unknown_city'))
            .($row->program_id !== null && $row->program?->name !== null ? ' · '.$row->program->name : '');

        return $row->city_wide ? $name.' · '.__('centers.card.field_work') : $name;
    }

    /**
     * Running first, then everything still ahead, then stopped and ended.
     */
    private static function centerCardOrder(LocationState $state): int
    {
        return match ($state) {
            LocationState::Running => 0,
            LocationState::Stopped, LocationState::Ended => 2,
            default => 1,
        };
    }

    /**
     * The working days as words: a run of days as "Sun – Thu", scattered
     * days one by one, none as the organisation's usual week.
     *
     * @param  list<int>|null  $days  ISO weekdays, 1 = Monday … 7 = Sunday
     */
    public static function workingWeekLabel(?array $days): string
    {
        $days = array_values(array_unique(array_filter(array_map(intval(...), $days ?? []), fn (int $day): bool => $day >= 1 && $day <= 7)));

        if ($days === []) {
            return __('centers.card.usual_week');
        }

        $name = fn (int $day): string => CarbonImmutable::create(2026, 1, 4)->addDays($day)->translatedFormat('D');

        // Weeks here start on Saturday, so a run is read in that order.
        $order = [6, 7, 1, 2, 3, 4, 5];
        $picked = array_values(array_filter($order, fn (int $day): bool => in_array($day, $days, true)));
        $positions = array_map(fn (int $day): int => (int) array_search($day, $order, true), $picked);
        $isRun = count($picked) >= 3 && end($positions) - $positions[0] === count($picked) - 1;

        return $isRun
            ? $name($picked[0]).' – '.$name($picked[count($picked) - 1])
            : implode(' · ', array_map($name, $picked));
    }
}
