<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Models\DonorProposal;
use App\Models\HrEmployee;
use App\Models\ProposalLocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The read-only Gantt payload of the funding agreement page: the proposal
 * that won the agreement, the centers its grant funds (each drawn over its
 * own period) and the agreement's own transfers and donor reports.
 *
 * Rows share the shape BuildsLocationGantt produces, so the same x-ui.gantt
 * engine draws them.
 *
 * @phpstan-import-type GanttRow from BuildsLocationGantt
 *
 * @phpstan-type GanttRelation array{from: string, to: string, type: string}
 */
trait BuildsPortfolioGantt
{
    use BuildsLocationGantt;

    /**
     * @return array<string, mixed>
     */
    protected function agreementGanttPayload(DonorProposal $agreement): array
    {
        $proposal = $agreement->proposal()->first(['id', 'slug', 'name', 'status', 'planned_date_begin', 'planned_date_end', 'actual_date_begin', 'actual_date_end', 'extended_date_end']);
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

            // The proposal delivers at its own centers (D-93). Every center
            // follows the proposal's dates unless it joined later or stopped
            // earlier, so each one is drawn over its own period.
            $centers = $proposal->locations()
                ->select(['id', 'proposal_id', 'program_id', 'city_id', 'city_wide', 'responsible_employee_id', 'joined_on', 'stopped_on', 'template_confirmed_at'])
                ->with(['program:id', 'responsible:id,first_name_en,last_name_en,first_name_ar,last_name_ar', 'city:id,name_en,name_ar', 'centers', 'ownerAssignment'])
                ->orderBy('sort')
                ->orderBy('id')
                ->get()
                ->each(fn (ProposalLocation $center) => $center->setRelation('proposal', $proposal))
                ->sortBy(fn (ProposalLocation $center): string => ($center->periodStart()?->toDateString() ?? '9999-12-31').'#'.str_pad((string) $center->id, 10, '0', STR_PAD_LEFT))
                ->values();

            if ($centers->isNotEmpty()) {
                $groupAt = $rows->count();
                $rows->push($this->ganttGroupRow('delivery', '2', __('gantt.delivery')));

                foreach ($centers as $index => $center) {
                    $this->pushLocationBranch($center, 'delivery', 1, '2.'.($index + 1), $rows);
                }

                $this->rollUp($rows, $groupAt);
            }
        }

        $this->pushObligationRows($agreement->id, $rows);

        return $this->readOnlyPayload($rows, []);
    }

    /**
     * One center's bar, over its own period, linking to its card on the
     * proposal page.
     *
     * @param  Collection<int, GanttRow>  $rows
     */
    private function pushLocationBranch(ProposalLocation $center, string $parentRowId, int $depth, string $wbs, Collection $rows): void
    {
        $state = $center->state();
        $start = $center->periodStart();

        $rows->push($this->ganttRow(
            id: 'center-'.$center->id,
            parent: $parentRowId,
            depth: $depth,
            kind: 'center',
            wbs: $wbs,
            name: $center->headline(),
            start: $start,
            end: $center->periodEnd() ?? $start,
            status: $state->value,
            statusLabel: $state->label(),
            tone: $this->locationTone($state),
            owner: $center->responsible?->name,
            ownerAvatar: $center->responsible === null ? null : HrEmployee::avatarUrl($center->responsible->id),
            url: $center->url(),
        ) + [
            'program' => $center->relationLoaded('program') ? $center->program?->name : null,
        ]);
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
     * The one progress map of the agreement Gantt (percent). Rejected shows
     * no progress; on hold keeps the submitted figure; the retired final
     * reports status only renders history.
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

    /**
     * The bar colour of a center, read from its state: running is work in
     * progress, an ended center is done, a stopped one is greyed out and a
     * declined one needs someone's attention.
     */
    private function locationTone(LocationState $state): string
    {
        return match ($state) {
            LocationState::Running => 'warn',
            LocationState::Ended => 'good',
            LocationState::Stopped => 'muted',
            LocationState::Declined => 'critical',
            LocationState::NotFunded, LocationState::WaitingForResponsible, LocationState::WaitingForTemplate, LocationState::NotStarted => 'neutral',
        };
    }
}
