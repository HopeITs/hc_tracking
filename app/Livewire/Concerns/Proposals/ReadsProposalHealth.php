<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Proposals;

use App\Enums\ProposalStatus;
use App\Enums\TaskStatus;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\HrCenter;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\Report;
use App\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;

/**
 * What proposals/show says is coming: the dated deadline list.
 *
 * Used by proposals/show only. It reads the page's #[Computed] proposal()
 * and the readings of ReadsProposalFunding and ReadsProposalDelivery;
 * canViewAgreements() comes from ChecksFinanceVisibility.
 *
 * @property-read Proposal $proposal  #[Computed] proposal()
 * @property-read Collection<int, DonorProposal> $agreements  #[Computed] agreements()
 * @property-read Collection<int, ProposalLocation> $places  #[Computed] places()
 * @property-read Collection<int, Task> $tasks  #[Computed] tasks()
 * @property-read \Illuminate\Support\Collection<int, Report> $reports  #[Computed] reports()
 * @property-read Collection<int, DonorReport> $donorReports  #[Computed] donorReports()
 * @property-read list<array{key: string, kind: string, date: CarbonImmutable, title: string, detail: string, state: string, days: int, url: string|null, tab: string}> $deadlines  #[Computed] deadlines()
 */
trait ReadsProposalHealth
{
    /** How many days ahead a deadline counts as due soon. */
    private const SOON_DAYS = 30;

    /**
     * Everything this grant still owes or is owed, on one dated list.
     *
     * Pending tranches, reports not yet submitted, open tasks, a center's
     * planned stop and the grant's own end. Finished items are left out — a deadline that
     * has been met is history, and the status and funding tabs hold it.
     * Undated pending tranches have no deadline and are counted elsewhere.
     *
     * @return list<array{key: string, kind: string, date: CarbonImmutable, title: string, detail: string, state: string, days: int, url: string|null, tab: string}>
     */
    #[Computed]
    public function deadlines(): array
    {
        $today = CarbonImmutable::today();
        $items = [];

        $push = function (string $key, string $kind, CarbonImmutable $date, string $title, string $detail, ?string $url, string $tab) use (&$items, $today): void {
            $days = (int) $today->diffInDays($date, false);

            $items[] = [
                'key' => $key,
                'kind' => $kind,
                'date' => $date,
                'title' => $title,
                'detail' => $detail,
                'state' => match (true) {
                    $days < 0 => 'overdue',
                    $days <= self::SOON_DAYS => 'soon',
                    default => 'later',
                },
                'days' => $days,
                'url' => $url,
                'tab' => $tab,
            ];
        };

        foreach ($this->agreements as $agreement) {
            foreach ($agreement->transfers as $transfer) {
                // Only money the donor has still to send is a deadline; a sent
                // tranche is in transit and waits on the bank, not the donor.
                if (! in_array($transfer->state(), ['late', 'upcoming'], true) || $transfer->scheduled_date === null) {
                    continue;
                }

                $push(
                    'transfer-'.$transfer->id,
                    'transfer',
                    $transfer->scheduled_date,
                    __('proposals.tranche_from_donor', ['donor' => $agreement->donor->name]),
                    number_format((float) $transfer->payment_amount, 2).' '.$transfer->amount_transfered_currency?->value,
                    route('funding-agreements.show', $agreement),
                    'funding',
                );
            }
        }

        foreach ($this->donorReports as $donorReport) {
            if ($donorReport->isSubmitted()) {
                continue;
            }

            $push(
                'donor-report-'.$donorReport->id,
                'donor-report',
                $donorReport->due_on,
                $donorReport->title,
                __('proposals.donor_report_for', ['donor' => $donorReport->donorProposal->donor->name, 'type' => $donorReport->type->label()]),
                route('funding-agreements.show', $donorReport->donorProposal),
                'funding',
            );
        }

        foreach ($this->reports as $report) {
            if (! $this->reportIsOwed($report)) {
                continue;
            }

            $push(
                'report-'.$report->id,
                'report',
                $report->planned_date,
                __('proposals.report_on_indicator', ['indicator' => $report->planIndicator->indicator->name]),
                PlanIndicator::placeLabels([$report->planIndicator])[$report->plan_indicator_id] ?? __('common.organisation_wide'),
                route('reports.show', $report),
                'reports',
            );
        }

        foreach ($this->tasks as $task) {
            if ($task->status === TaskStatus::Done || $task->due_date === null) {
                continue;
            }

            $push(
                'task-'.$task->id,
                'task',
                $task->due_date,
                $task->title,
                $task->status->label(),
                route('tasks.show', $task),
                'tasks',
            );
        }

        // A center follows the proposal's end; only a stop set ahead of time
        // (on the row, or on one of its HR centers) is a date of its own.
        foreach ($this->places as $place) {
            foreach ($place->centers->isEmpty() ? [[null, $place->stopped_on]] : $place->centers->map(fn (ProposalLocationCenter $center): array => [$center->center_id, $center->stopped_on])->all() as [$centerId, $stopsOn]) {
                if ($stopsOn === null || $stopsOn->lt($today)) {
                    continue;
                }

                $name = $centerId === null ? $place->label() : (HrCenter::remembered($centerId)->name ?? $place->label());
                $push(
                    'center-'.$place->id.'-'.($centerId ?? 0),
                    'center',
                    $stopsOn,
                    __('centers.deadline.stops', ['name' => $name]),
                    $place->program?->name ?? '',
                    $place->url(),
                    'projects',
                );
            }
        }

        $grantEnd = $this->proposal->effectiveDateEnd() ?? $this->proposal->planned_date_end;

        if ($grantEnd !== null && $this->proposal->actual_date_end === null && ! in_array($this->proposal->status, [ProposalStatus::Completed, ProposalStatus::Rejected], true)) {
            $push('grant-end', 'grant', $grantEnd, __('proposals.grant_term_ends'), $this->proposal->name, null, $this->canViewAgreements() ? 'funding' : 'status');
        }

        usort($items, fn (array $a, array $b): int => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);

        return $items;
    }
}
