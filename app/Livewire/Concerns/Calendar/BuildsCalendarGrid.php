<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Calendar;

use App\Enums\ProposalStatus;
use App\Enums\ReviewStage;
use App\Models\Donor;
use App\Models\DonorReport;
use App\Models\MonthlyReport;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalStatusNote;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\Task;
use App\Models\TransfersTracking;
use App\Models\User;
use App\Support\Locations\MonthlyReportsAtRows;
use App\Support\MonthlyReportNames;
use App\Support\MonthlyReportPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;

/**
 * The calendar grid on calendar/index: the days on screen and every item
 * grouped by the day it falls on, one query per type, each skipped when its
 * type is filtered out or the viewer may not see it.
 *
 * Used by calendar/index only. The page provides the #[Url] viewMode;
 * activeMonth() and periodDays() come from NavigatesCalendarPeriods,
 * scopedEmployeeIds() from ScopesCalendarPeople, isTypeShown() and
 * canViewDonors() from FiltersCalendarTypes, canViewAgreements() from
 * ChecksFinanceVisibility.
 *
 * @property string $viewMode
 * @property bool $showTasks
 * @property bool $showReports
 * @property bool $showDonors
 * @property bool $showCenters
 */
trait BuildsCalendarGrid
{
    /**
     * The place of each template already named this request (monthlyReportPlace()).
     *
     * @var array<int, string>
     */
    protected array $monthlyReportPlaces = [];

    /**
     * The calendar grid. In month view, full weeks covering the active
     * month (padded with the tail of adjacent months). In day/4-days/week
     * view, the plain list of visible days instead — `weeks` is null then
     * and `days` is populated, and vice versa in month view.
     *
     * @return array{month: CarbonImmutable, weeks: ?array<int, array<int, CarbonImmutable>>, days: ?array<int, CarbonImmutable>, tasksByDay: \Illuminate\Support\Collection<string, Collection<int, Task>>, reportsByDay: \Illuminate\Support\Collection<string, Collection<int, Report>>, monthlyReportsByDay: \Illuminate\Support\Collection<string, Collection<int, MonthlyReport>>, proposalsByDay: \Illuminate\Support\Collection<string, Collection<int, Proposal>>, transfersByDay: \Illuminate\Support\Collection<string, Collection<int, TransfersTracking>>, donorFollowUpsByDay: \Illuminate\Support\Collection<string, Collection<int, Donor>>, donorReportsByDay: \Illuminate\Support\Collection<string, Collection<int, DonorReport>>, centerStartsByDay: \Illuminate\Support\Collection<string, Collection<int, ProposalLocation>>, centerEndsByDay: \Illuminate\Support\Collection<string, Collection<int, ProposalLocation>>, reviewMeetingsByDay: \Illuminate\Support\Collection<string, Collection<int, ProposalStatusNote>>, unscheduledTasks: Collection<int, Task>, nowOffsetPercent: float}
     */
    #[Computed]
    public function calendar(): array
    {
        if ($this->viewMode === 'month') {
            $month = $this->activeMonth();
            $gridStart = $month->startOfWeek(CarbonImmutable::SUNDAY);
            $gridEnd = $month->endOfMonth()->endOfWeek(CarbonImmutable::SATURDAY);

            $weeks = [];
            $cursor = $gridStart;
            while ($cursor->lte($gridEnd)) {
                $week = [];
                for ($i = 0; $i < 7; $i++) {
                    $week[] = $cursor;
                    $cursor = $cursor->addDay();
                }
                $weeks[] = $week;
            }

            $days = null;
        } else {
            $days = $this->periodDays();
            $month = $days[0];
            $gridStart = $days[0];
            $gridEnd = end($days);
            $weeks = null;
        }

        $now = CarbonImmutable::now();

        $employeeIds = $this->scopedEmployeeIds();

        $tasksByDay = $employeeIds === [] || ! $this->showTasks
            ? new Collection
            : Task::query()
                ->select(['id', 'slug', 'title', 'status', 'due_date', 'created_by'])
                ->whereHas('taskAssignees', fn (Builder $query) => $query->whereIn('employee_id', $employeeIds))
                ->whereNotNull('due_date')
                ->whereBetween('due_date', [$gridStart->toDateString(), $gridEnd->toDateString()])
                ->orderBy('due_date')
                ->get()
                ->groupBy(fn (Task $task): string => $task->due_date->toDateString());

        $reportUserIds = $employeeIds === []
            ? []
            : User::query()->whereIn('employee_id', $employeeIds)->pluck('id')->all();

        $reportsByDay = $reportUserIds === [] || ! $this->showReports
            ? new Collection
            : Report::query()
                ->select(['id', 'plan_indicator_id', 'user_id', 'status', 'planned_date'])
                ->whereIn('user_id', $reportUserIds)
                ->whereBetween('planned_date', [$gridStart->toDateString(), $gridEnd->toDateString()])
                ->with('planIndicator.indicator:id,name')
                ->orderBy('planned_date')
                ->get()
                ->groupBy(fn (Report $report): string => $report->planned_date->toDateString());

        $monthlyReportsByDay = $employeeIds === [] || ! $this->isTypeShown('monthly_report')
            ? new \Illuminate\Support\Collection
            : $this->scopedMonthlyReports($employeeIds, $reportUserIds)
                // A month's report falls due a few working days after that
                // month ends, so the reports due on screen belong to months
                // up to two before the first day shown.
                ->whereBetween('period', [$gridStart->subMonths(2)->startOfMonth()->toDateString(), $gridEnd->toDateString()])
                ->get()
                ->filter(fn (MonthlyReport $report): bool => $this->monthlyReportDueOn($report)->betweenIncluded($gridStart, $gridEnd))
                ->sortBy(fn (MonthlyReport $report): int => $this->monthlyReportDueOn($report)->getTimestamp())
                ->groupBy(fn (MonthlyReport $report): string => $this->monthlyReportDueOn($report)->toDateString());

        $unscheduledTasks = $employeeIds === [] || ! $this->showTasks
            ? new Collection
            : Task::query()
                ->select(['id', 'slug', 'title', 'status', 'priority', 'due_date', 'created_by'])
                ->whereHas('taskAssignees', fn (Builder $query) => $query->whereIn('employee_id', $employeeIds))
                ->whereNull('due_date')
                ->orderBy('title')
                ->get();

        // Proposals, transfers and donors carry no direct "responsible employee"
        // column of their own — the ownership signal in the schema is the
        // location row's `responsible_employee_id` (Y-16, D-93), so anything
        // funding/funded-by one of my places counts as "mine" here, the same
        // proxy every one of these queries uses. Each of them is money-adjacent,
        // so each is skipped outright unless the viewer holds the matching view
        // permission (see canSeeType()).
        $ownedProposalIds = $employeeIds === []
            ? []
            : ProposalLocation::query()->whereIn('responsible_employee_id', $employeeIds)->pluck('proposal_id')->filter()->unique()->values()->all();

        $myCenterDates = $employeeIds === [] || ! $this->showCenters
            ? new \Illuminate\Support\Collection
            : $this->centerDates($employeeIds)->filter(fn (array $entry): bool => $entry['date']->betweenIncluded($gridStart, $gridEnd));
        $centerStartsByDay = $this->centersByDay($myCenterDates, starts: true);
        $centerEndsByDay = $this->centersByDay($myCenterDates, starts: false);

        $proposalsByDay = $ownedProposalIds === [] || ! $this->isTypeShown('proposal')
            ? new Collection
            : Proposal::query()
                ->select(['id', 'slug', 'name', 'status', 'planned_date_end', 'actual_date_end', 'extended_date_end'])
                ->whereKey($ownedProposalIds)
                // A rejected or completed proposal has no deadline left to watch.
                ->whereNotIn('status', [ProposalStatus::Rejected, ProposalStatus::Completed])
                ->whereRaw('(case when status = ? and extended_date_end is not null then extended_date_end else planned_date_end end) between ? and ?', [ProposalStatus::Active->value, $gridStart->toDateString(), $gridEnd->toDateString()])
                ->orderByRaw('(case when status = ? and extended_date_end is not null then extended_date_end else planned_date_end end)', [ProposalStatus::Active->value])
                ->get()
                ->groupBy(fn (Proposal $proposal): string => $proposal->calendarEndDate()->toDateString());

        $transfersByDay = $ownedProposalIds === [] || ! $this->isTypeShown('transfer')
            ? new Collection
            : TransfersTracking::query()
                ->select(['id', 'donor_proposal_id', 'scheduled_date', 'payment_amount', 'amount_transfered_currency', 'ar_status'])
                ->whereNotNull('scheduled_date')
                ->whereBetween('scheduled_date', [$gridStart->toDateString(), $gridEnd->toDateString()])
                ->whereHas('donorProposal', fn (Builder $query) => $query->whereIn('proposal_id', $ownedProposalIds))
                ->with('donorProposal:id,slug,donor_id,proposal_id', 'donorProposal.donor:id,name')
                ->orderBy('scheduled_date')
                ->get()
                ->groupBy(fn (TransfersTracking $transfer): string => $transfer->scheduled_date->toDateString());

        $donorFollowUpsByDay = $ownedProposalIds === [] || ! $this->showDonors || ! $this->canViewDonors()
            ? new Collection
            : Donor::query()
                ->select(['id', 'slug', 'name', 'next_step', 'next_step_due_on'])
                ->whereNotNull('next_step_due_on')
                ->whereBetween('next_step_due_on', [$gridStart->toDateString(), $gridEnd->toDateString()])
                ->whereHas('proposals', fn (Builder $query) => $query->whereKey($ownedProposalIds))
                ->orderBy('next_step_due_on')
                ->get()
                ->groupBy(fn (Donor $donor): string => $donor->next_step_due_on->toDateString());

        $donorReportsByDay = $ownedProposalIds === [] || ! $this->showDonors || ! $this->canViewAgreements()
            ? new Collection
            : DonorReport::query()
                ->select(['id', 'donor_proposal_id', 'title', 'due_on', 'submitted_on'])
                ->whereBetween('due_on', [$gridStart->toDateString(), $gridEnd->toDateString()])
                ->whereHas('donorProposal', fn (Builder $query) => $query->whereIn('proposal_id', $ownedProposalIds))
                ->with('donorProposal:id,slug')
                ->orderBy('due_on')
                ->get()
                ->groupBy(fn (DonorReport $report): string => $report->due_on->toDateString());

        // Review meetings (T07) on the note that opened a review stage, for the
        // people asked to review it. Someone without proposals.view reviews
        // only as themselves, so the people filter never shows them others'.
        $ownEmployeeId = $this->employeeId();
        $reviewEmployeeIds = $this->canViewProposals() ? $employeeIds : ($ownEmployeeId === null ? [] : [$ownEmployeeId]);

        $reviewMeetingsByDay = $reviewEmployeeIds === [] || ! $this->showProposals
            ? new Collection
            : ProposalStatusNote::query()
                ->select(['id', 'proposal_id', 'status', 'meeting_at'])
                ->whereBetween('meeting_at', [$gridStart->startOfDay(), $gridEnd->endOfDay()])
                ->where(function (Builder $query) use ($reviewEmployeeIds): void {
                    foreach (ReviewStage::cases() as $stage) {
                        $query->orWhere(fn (Builder $stageQuery) => $stageQuery
                            ->where('status', $stage->reviewStatus())
                            ->whereHas('proposal.reviewers', fn (Builder $reviewers) => $reviewers->whereIn('employee_id', $reviewEmployeeIds)->where('stage', $stage->value)));
                    }
                })
                ->with('proposal:id,slug,name')
                ->orderBy('meeting_at')
                ->get()
                ->groupBy(fn (ProposalStatusNote $note): string => $note->meeting_at->toDateString());

        return [
            'month' => $month,
            'weeks' => $weeks,
            'days' => $days,
            'tasksByDay' => $tasksByDay,
            'reportsByDay' => $reportsByDay,
            'monthlyReportsByDay' => $monthlyReportsByDay,
            'proposalsByDay' => $proposalsByDay,
            'transfersByDay' => $transfersByDay,
            'donorFollowUpsByDay' => $donorFollowUpsByDay,
            'donorReportsByDay' => $donorReportsByDay,
            'centerStartsByDay' => $centerStartsByDay,
            'centerEndsByDay' => $centerEndsByDay,
            'reviewMeetingsByDay' => $reviewMeetingsByDay,
            'unscheduledTasks' => $unscheduledTasks,
            'nowOffsetPercent' => ($now->hour * 60 + $now->minute) / (24 * 60) * 100,
        ];
    }

    /**
     * The monthly reports the calendar shows for these people: reports of
     * the templates they prepare as a row's responsible (Y-18,
     * MonthlyReportsAtRows::preparedTemplateIds()), or that one of them
     * prepared, limited to the months that must be reported
     * (MonthlyReportPeriods::whereRequired()), the same rule the Report
     * Tracker and the alert scanners use for a report's deadline.
     *
     * @param  array<int, int>  $employeeIds
     * @param  array<int, int>  $preparerUserIds
     * @return Builder<MonthlyReport>
     */
    protected function scopedMonthlyReports(array $employeeIds, array $preparerUserIds): Builder
    {
        $templateIds = $employeeIds === [] ? [] : app(MonthlyReportsAtRows::class)->preparedTemplateIds(ProposalLocation::query()
            ->with('centers')
            ->whereIn('responsible_employee_id', $employeeIds)
            ->get(['id', 'proposal_id', 'city_id', 'program_id', 'city_wide']));

        return MonthlyReport::query()
            ->select(['id', 'slug', 'report_template_id', 'period', 'status', 'prepared_by', 'revised_due_on'])
            ->with('template')
            ->tap(MonthlyReportPeriods::whereRequired(...))
            ->where(fn (Builder $query) => $query
                ->whereIn('report_template_id', $templateIds === [] ? [0] : $templateIds)
                ->orWhereIn('prepared_by', $preparerUserIds === [] ? [0] : $preparerUserIds));
    }

    /**
     * The first and the last day of every center these people are
     * responsible for, on a proposal the donor approved. A center runs over
     * its own period (spec 2026-12-09 §6.2): its joined and stopped dates,
     * else its proposal's, so the days are read in PHP from one read of the
     * rows — a person holds few centers.
     *
     * @param  array<int, int>  $employeeIds
     * @return \Illuminate\Support\Collection<int, array{center: ProposalLocation, starts: bool, date: CarbonImmutable}>
     */
    protected function centerDates(array $employeeIds): \Illuminate\Support\Collection
    {
        $centers = ProposalLocation::query()
            ->select(['id', 'proposal_id', 'city_id', 'city_wide', 'program_id', 'joined_on', 'stopped_on'])
            ->with(['city:id,name_en,name_ar', 'program:id', 'centers', 'proposal:id,slug,name,status,planned_date_begin,planned_date_end,actual_date_begin,actual_date_end,extended_date_end'])
            ->whereIn('responsible_employee_id', $employeeIds)
            ->whereHas('proposal', fn (Builder $proposal) => $proposal->whereIn('status', ProposalStatus::approvedByDonor()))
            ->orderBy('id')
            ->get();
        $dates = [];

        foreach ($centers as $center) {
            $start = $center->periodStart();
            $end = $center->periodEnd();

            if ($start !== null) {
                $dates[] = ['center' => $center, 'starts' => true, 'date' => $start];
            }

            if ($end !== null) {
                $dates[] = ['center' => $center, 'starts' => false, 'date' => $end];
            }
        }

        return collect($dates);
    }

    /**
     * The centers starting (or ending) on each day, in date order.
     *
     * @param  \Illuminate\Support\Collection<int, array{center: ProposalLocation, starts: bool, date: CarbonImmutable}>  $dates
     * @return \Illuminate\Support\Collection<string, Collection<int, ProposalLocation>>
     */
    private function centersByDay(\Illuminate\Support\Collection $dates, bool $starts): \Illuminate\Support\Collection
    {
        $byDay = [];

        foreach ($dates as $entry) {
            if ($entry['starts'] === $starts) {
                $byDay[$entry['date']->toDateString()][] = $entry['center'];
            }
        }

        ksort($byDay);

        return collect($byDay)->map(fn (array $centers): Collection => new Collection($centers));
    }

    /**
     * How the calendar names a monthly report's place: its template's place
     * (Y-18), read once per template.
     */
    public function monthlyReportPlace(MonthlyReport $report): string
    {
        return $this->monthlyReportPlaces[$report->report_template_id] ??= app(MonthlyReportNames::class)->place($report->template);
    }

    /**
     * The day a monthly report is due: its revised deadline when it was
     * returned late, else the configured number of working days
     * after its month ends, on its template's working calendar.
     */
    protected function monthlyReportDueOn(MonthlyReport $report): CarbonImmutable
    {
        $template = $report->template;

        return MonthlyReportPeriods::fromLoaded($template, new Collection, $this->templateWorkingDays($template))->effectiveDueDate($report);
    }

    /**
     * The template's working days, read once per eager-loaded template.
     *
     * @return list<int>|null
     */
    protected function templateWorkingDays(ReportTemplate $template): ?array
    {
        return once(fn (): ?array => MonthlyReportPeriods::workingDaysOf([$template])[$template->id] ?? null);
    }
}
