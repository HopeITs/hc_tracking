<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Enums\ProjectStatus;
use App\Enums\ProposalPhase;
use App\Enums\ProposalStatus;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\HrEmployee;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Read-only Gantt payloads that look across projects, for the Timeline page
 * and the funding agreement page:
 *
 * - portfolio: project groups (by program, status or owner) → project;
 * - agreement: one funding agreement's proposal, funded delivery and its own
 *   transfers and donor reports.
 *
 * Rows share the shape BuildsProjectGantt produces, so the same x-ui.gantt
 * engine draws them.
 *
 * @phpstan-import-type GanttRow from BuildsProjectGantt
 *
 * @phpstan-type GanttRelation array{from: string, to: string, type: string}
 */
trait BuildsPortfolioGantt
{
    use BuildsProjectGantt;

    /** The ways the timeline can group its projects. */
    public const TIMELINE_GROUPINGS = ['program', 'status', 'owner'];

    /**
     * @return array<string, mixed>
     */
    protected function portfolioGanttPayload(?int $programId = null, ?string $status = null, string $groupBy = 'program'): array
    {
        $projects = $this->timelineProjects($programId, $status);

        $rows = $this->newGanttRows();
        $this->pushProjectGroups($projects, $groupBy, $rows);

        return $this->readOnlyPayload($rows, []);
    }

    /**
     * @return array<string, mixed>
     */
    protected function agreementGanttPayload(DonorProposal $agreement): array
    {
        $proposal = $agreement->proposal()->first(['id', 'name', 'status', 'planned_date_begin', 'planned_date_end', 'actual_date_begin', 'actual_date_end', 'extended_date_end']);
        $rows = $this->newGanttRows();

        if ($proposal !== null) {
            $rows->push($this->ganttGroupRow('fundraising', '1', __('gantt.fundraising')));
            $rows->push($this->ganttRow(
                id: 'proposal-'.$proposal->id,
                parent: 'fundraising',
                depth: 1,
                kind: 'proposal',
                wbs: '1.1',
                name: $proposal->name,
                start: $proposal->planned_date_begin,
                end: $proposal->planned_date_end ?? $proposal->planned_date_begin,
                actualStart: $proposal->actual_date_begin,
                actualEnd: $proposal->effectiveDateEnd(),
                progress: $this->proposalProgress($proposal->status),
                status: $proposal->status->value,
                statusLabel: $proposal->status->label(),
                tone: 'funding',
                url: $this->ganttViewerCan('proposals.view') ? route('proposals.show', $proposal) : null,
            ));
            $this->rollUp($rows, 0);

            // Y-17: the proposal delivers at its own location rows (D-93), and
            // pushProjectBranch() has taken a row since Y-16. Reading the
            // project pivot here showed nothing for a proposal whose places
            // have no project, which is every proposal from Y-17 on.
            $projects = $proposal->locations()
                ->select(['id', 'proposal_id', 'slug', 'status', 'start_date', 'end_date', 'program_id', 'city_id', 'city_wide', 'responsible_employee_id', 'schedule_weekend'])
                ->with(['program:id', 'responsible:id,first_name_en,last_name_en,first_name_ar,last_name_ar', 'city:id,name_en,name_ar', 'centers', 'proposal:id,name'])
                ->orderBy('start_date')
                ->orderBy('id')
                ->get();

            if ($projects->isNotEmpty()) {
                $groupAt = $rows->count();
                $rows->push($this->ganttGroupRow('delivery', '2', __('gantt.delivery')));

                foreach ($projects->values() as $index => $project) {
                    $this->pushProjectBranch($project, 'delivery', 1, '2.'.($index + 1), $rows);
                }

                $this->rollUp($rows, $groupAt);
            }
        }

        $this->pushObligationRows($agreement->id, $rows);

        return $this->readOnlyPayload($rows, []);
    }

    /**
     * The places on the timeline, narrowed by the page filters (Y-16, D-93).
     *
     * @return EloquentCollection<int, ProposalLocation>
     */
    private function timelineProjects(?int $programId, ?string $status): EloquentCollection
    {
        return ProposalLocation::query()
            ->select(['id', 'proposal_id', 'slug', 'status', 'start_date', 'end_date', 'program_id', 'city_id', 'city_wide', 'responsible_employee_id', 'schedule_weekend'])
            ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
            ->when($status !== null && $status !== '', fn ($query) => $query->where('proposal_locations.status', $status))
            ->with(['program:id', 'responsible:id,first_name_en,last_name_en,first_name_ar,last_name_ar', 'city:id,name_en,name_ar', 'centers', 'proposal:id,name'])
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * One group row per program, status or owner, each followed by its
     * projects. Group numbering continues after
     * whatever top-level rows are already on the chart.
     *
     * @param  EloquentCollection<int, ProposalLocation>  $projects
     * @param  Collection<int, GanttRow>  $rows
     */
    private function pushProjectGroups(EloquentCollection $projects, string $groupBy, Collection $rows): void
    {
        $groupIndex = $rows->where('depth', 0)->count();

        foreach ($this->groupProjects($projects, $groupBy) as $group) {
            $groupIndex++;
            $groupAt = $rows->count();
            $rows->push($this->ganttGroupRow($group['id'], (string) $groupIndex, $group['name']));

            foreach ($group['projects']->values() as $index => $project) {
                $this->pushProjectBranch($project, $group['id'], 1, $groupIndex.'.'.($index + 1), $rows);
            }

            $this->rollUp($rows, $groupAt);
        }
    }

    /**
     * @param  EloquentCollection<int, ProposalLocation>  $projects
     * @return list<array{id: string, name: string, projects: Collection<int, ProposalLocation>}>
     */
    private function groupProjects(EloquentCollection $projects, string $groupBy): array
    {
        if ($groupBy === 'status') {
            $groups = [];

            foreach (ProjectStatus::live() as $status) {
                $inStatus = $projects->filter(fn (ProposalLocation $project): bool => $project->status === $status);

                if ($inStatus->isNotEmpty()) {
                    $groups[] = ['id' => 'status-'.$status->value, 'name' => $status->label(), 'projects' => $inStatus];
                }
            }

            return $groups;
        }

        if ($groupBy === 'owner') {
            return array_values($projects
                ->toBase()
                ->groupBy(fn (ProposalLocation $project): int => (int) $project->responsible_employee_id)
                ->map(
                    /** @param Collection<int, ProposalLocation> $owned */
                    fn (Collection $owned, int $userId): array => [
                        'id' => 'owner-'.($userId === 0 ? 'none' : $userId),
                        'name' => $owned->first()->responsible->name ?? (string) __('gantt.no_owner'),
                        'projects' => $owned,
                    ],
                )
                ->sortBy(fn (array $group): string => ($group['id'] === 'owner-none' ? '1' : '0').mb_strtolower($group['name']))
                ->all());
        }

        $index = 0;

        return array_values($projects
            ->toBase()
            ->groupBy(fn (ProposalLocation $project): string => $project->program->name ?? '—')
            ->sortKeys()
            ->map(
                /** @param Collection<int, ProposalLocation> $inProgram */
                function (Collection $inProgram, int|string $name) use (&$index): array {
                    return ['id' => 'program-'.(++$index), 'name' => (string) $name, 'projects' => $inProgram];
                },
            )
            ->all());
    }

    /**
     * One project summary row.
     *
     * @param  Collection<int, GanttRow>  $rows
     */
    private function pushProjectBranch(ProposalLocation $project, string $parentRowId, int $depth, string $wbs, Collection $rows): void
    {
        $rowId = 'project-'.$project->id;

        $rows->push($this->ganttRow(
            id: $rowId,
            parent: $parentRowId,
            depth: $depth,
            kind: 'project',
            wbs: $wbs,
            name: $project->headline(),
            start: $project->start_date,
            end: $project->end_date ?? $project->start_date,
            status: $project->status->value,
            statusLabel: $project->status->label(),
            tone: $this->projectTone($project),
            owner: $project->responsible?->name,
            ownerAvatar: $project->responsible === null ? null : HrEmployee::avatarUrl($project->responsible->id),
            url: route('projects.show', $project),
        ) + [
            'planUrl' => route('projects.show', $project),
            'program' => $project->relationLoaded('program') ? $project->program?->name : null,
        ]);
    }

    /**
     * A proposal bar: its lifecycle span, donors and, for a viewer holding
     * funding-agreements.view, the money signed on it.
     *
     * @return GanttRow
     */
    private function proposalRow(Proposal $proposal, string $parent, int $depth, string $wbs): array
    {
        $donors = $proposal->relationLoaded('donors') ? $proposal->donors : $proposal->donorNames;

        return $this->ganttRow(
            id: 'proposal-'.$proposal->id,
            parent: $parent,
            depth: $depth,
            kind: 'proposal',
            wbs: $wbs,
            name: $proposal->name,
            start: $proposal->planned_date_begin,
            end: $proposal->planned_date_end ?? $proposal->planned_date_begin,
            actualStart: $proposal->actual_date_begin,
            actualEnd: $proposal->effectiveDateEnd(),
            progress: $this->proposalProgress($proposal->status),
            status: $proposal->status->value,
            statusLabel: $proposal->status->label(),
            tone: $this->proposalTone($proposal),
            owner: $donors->pluck('name')->unique()->implode(', ') ?: null,
            url: route('proposals.show', $proposal),
            money: $this->ganttViewerCan('funding-agreements.view')
                ? $this->ganttMoney($donors->map(function (Donor $donor): array {
                    // The donor_proposal row donors() loads with budget and currency.
                    $pivot = $donor->getRelation('pivot');

                    return [$pivot->budget, $pivot->currency];
                }))
                : null,
        );
    }

    /**
     * The donor relation to eager-load on a proposal bar. Only a viewer of
     * funding-agreements gets the one that carries the budget pivot; everyone
     * else gets names alone, so a budget is never loaded for them.
     */
    private function proposalDonorRelation(): string
    {
        return $this->ganttViewerCan('funding-agreements.view') ? 'donors:id,name' : 'donorNames:id,name';
    }

    /**
     * An empty relation list for pushObligationRows() to fill.
     *
     * @return Collection<int, GanttRelation>
     */
    private function newGanttRelations(): Collection
    {
        return new Collection;
    }

    /**
     * @param  Collection<int, GanttRow>  $rows
     * @param  list<array<string, mixed>>  $links
     * @param  list<array{from: string, to: string, type: string}>  $relations
     * @return array<string, mixed>
     */
    private function readOnlyPayload(Collection $rows, array $links, array $relations = []): array
    {
        $today = CarbonImmutable::today()->toDateString();
        $dates = $rows->flatMap(fn (array $row): array => [$row['start'], $row['end'], $row['actualStart'], $row['actualEnd']])->push($today)->filter();
        $ids = $rows->pluck('id')->flip();

        return [
            'rows' => $rows->map(fn (array $row): array => $row + ['float' => null, 'critical' => false, 'predecessors' => '', 'baselineStart' => null, 'baselineEnd' => null])->values()->all(),
            'links' => $links,
            'relations' => array_values(array_filter($relations, fn (array $relation): bool => $ids->has($relation['from']) && $ids->has($relation['to']))),
            'baselines' => [],
            'baselineId' => null,
            'weekend' => 'sat-sun',
            'from' => $dates->min(),
            'to' => $dates->max(),
            'today' => $today,
        ];
    }

    /**
     * How far along the fundraising lifecycle a proposal is, for its bar.
     *
     * The one progress map of the portfolio Gantt (percent). Rejected shows no
     * progress; on hold keeps the submitted figure; the retired final reports
     * status only renders history.
     */
    private function proposalProgress(ProposalStatus $status): int
    {
        return match ($status) {
            ProposalStatus::ConceptNote => 5,
            ProposalStatus::ConceptNoteReview => 8,
            ProposalStatus::ConceptNoteSubmitted => 10,
            ProposalStatus::ProposalDraft => 15,
            ProposalStatus::ProposalReview => 22,
            ProposalStatus::Submitted, ProposalStatus::OnHold => 30,
            ProposalStatus::Approved => 45,
            ProposalStatus::Rejected => 0,
            ProposalStatus::Active => 65,
            ProposalStatus::FinalReports => 90,
            ProposalStatus::Completed => 100,
        };
    }

    private function proposalTone(Proposal $proposal): string
    {
        $phase = $proposal->status->phase();
        $beforeApproval = in_array($phase, [ProposalPhase::Ideation, ProposalPhase::Planning], true);
        $overdue = $proposal->planned_date_end->isPast() && $beforeApproval;

        return match (true) {
            $proposal->status === ProposalStatus::Rejected => 'muted',
            $proposal->status === ProposalStatus::Completed => 'good',
            $overdue => 'critical',
            $beforeApproval => 'neutral',
            default => 'funding',
        };
    }

    private function projectTone(ProposalLocation $project): string
    {
        return match (true) {
            $project->status === ProjectStatus::Archived => 'muted',
            $project->status === ProjectStatus::Closed => 'good',
            $project->end_date !== null && $project->end_date->isPast() && $project->status->isOpen() => 'critical',
            $project->status === ProjectStatus::Active => 'warn',
            default => 'neutral',
        };
    }
}
