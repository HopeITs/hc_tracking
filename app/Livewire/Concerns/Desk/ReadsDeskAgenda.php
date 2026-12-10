<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Desk;

use App\Enums\ArStatus;
use App\Enums\MonthlyReportStatus;
use App\Enums\ReportStatus;
use App\Enums\TaskStatus;
use App\Models\DonorReport;
use App\Models\FundingAgreementInstallment;
use App\Models\MonthlyReport;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\Task;
use App\Models\TransfersTracking;
use App\Support\Locations\MonthlyReportsAtRows;
use App\Support\MonthlyReportNames;
use App\Support\MonthlyReportPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * My agenda (user decision 2026-10-27): every dated item between two days
 * that involves the viewer, soonest first, for the Coming up panel. Tasks
 * assigned to or created by them; monthly reports still in draft
 * at their centers or prepared by them, on their due date, for months
 * inside their center's period (MonthlyReportPeriods); indicator
 * reports still in draft (reports viewers); pending tranches (transfers
 * viewers; once sent, one past its date is in transit, not overdue); and the donor reports they are responsible for. Proposals carry
 * no deadline column, so none appear. Each query keeps the module checks.
 *
 * Calls transferHref() and taskParentName() from ReadsDashboardAttention.
 */
trait ReadsDeskAgenda
{
    /**
     * @return Collection<int, array{key: string, kind: string, date: CarbonImmutable, title: string, context: string, source: string|null, href: string}>
     */
    protected function agendaBetween(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $user = auth()->user();
        $employeeId = $user->employee_id ?? 0;
        $window = [$from->toDateString(), $to->toDateString()];

        $tasks = $this->visible(Task::query(), 'tasks')
            ->select(['id', 'source_type', 'source_id', 'title', 'slug', 'due_date'])
            ->with('source')
            ->where('status', '!=', TaskStatus::Done)
            ->where(fn (Builder $query) => $query->where('created_by', $user->id)->orWhereHas('taskAssignees', fn (Builder $assignee) => $assignee->where('employee_id', $employeeId)))
            ->whereBetween('due_date', $window)
            ->get()
            ->map(fn (Task $task): array => [
                'key' => 'task-'.$task->id,
                'kind' => 'task',
                'date' => $task->due_date,
                'title' => $task->title,
                'context' => $this->taskParentName($task),
                'source' => $this->taskParentName($task),
                'href' => route('tasks.show', $task),
            ]);

        // My reports (Y-18): the templates I prepare as a row's responsible
        // (MonthlyReportsAtRows::preparedTemplateIds), or the ones I prepared.
        $preparedTemplateIds = app(MonthlyReportsAtRows::class)->preparedTemplateIds(ProposalLocation::query()
            ->with('centers')
            ->where('responsible_employee_id', $employeeId)
            ->get(['id', 'proposal_id', 'city_id', 'program_id', 'city_wide']));

        $monthlyReports = $this->visible(MonthlyReport::query(), 'reports')
            ->select(['id', 'slug', 'report_template_id', 'period', 'prepared_by', 'revised_due_on'])
            ->with('template')
            ->where('status', MonthlyReportStatus::Draft)
            ->where(fn (Builder $query) => $query->whereIn('report_template_id', $preparedTemplateIds === [] ? [0] : $preparedTemplateIds)->orWhere('prepared_by', $user->id))
            ->whereBetween('period', [$from->subMonths(2)->startOfMonth()->toDateString(), $to->toDateString()])
            ->tap(MonthlyReportPeriods::whereInsidePeriod(...))
            ->get();
        $workingDays = MonthlyReportPeriods::workingDaysOf($monthlyReports->pluck('template')->unique('id')->values());
        $places = app(MonthlyReportNames::class)->placesFor($monthlyReports->pluck('template'));
        $monthlyReports = $monthlyReports
            ->map(fn (MonthlyReport $report): array => [
                'key' => 'monthly-report-'.$report->id,
                'kind' => 'monthly-report',
                'date' => MonthlyReportPeriods::fromLoaded($report->template, new EloquentCollection, $workingDays[$report->report_template_id] ?? null)->effectiveDueDate($report),
                'title' => (string) __('desk.agenda_monthly_report', ['month' => $report->period->translatedFormat('F Y')]),
                'context' => $places[$report->report_template_id] ?? '—',
                'source' => $places[$report->report_template_id] ?? null,
                'href' => route('monthly-reports.show', $report),
            ])
            ->filter(fn (array $item): bool => $item['date']->betweenIncluded($from, $to));

        $reports = $this->visible(Report::query(), 'reports')
            ->select(['id', 'plan_indicator_id', 'planned_date'])
            ->with(['planIndicator:id,indicator_id', 'planIndicator.indicator:id,name'])
            ->where('status', ReportStatus::Draft)
            ->where('user_id', $user->id)
            ->whereBetween('planned_date', $window)
            ->get()
            ->map(fn (Report $report): array => [
                'key' => 'report-'.$report->id,
                'kind' => 'report',
                'date' => $report->planned_date,
                'title' => $report->planIndicator?->indicator->name ?? (string) __('dashboard.report'),
                'context' => (string) __('dashboard.report_due'),
                'source' => null,
                'href' => route('reports.show', $report),
            ]);

        $canViewInstallments = $this->canViewFundingPosition();
        $transfers = ! $this->canView('transfers') ? new Collection : TransfersTracking::query()
            ->select(['id', 'donor_proposal_id', 'payment_amount', 'amount_transfered_currency', 'scheduled_date'])
            ->with(['donorProposal:id,donor_id', 'donorProposal.donor:id,name'])
            ->where('ar_status', ArStatus::Pending)
            ->whereBetween('scheduled_date', $window)
            ->when($canViewInstallments, fn (Builder $query) => $query->where(fn (Builder $transfer) => $transfer
                ->whereNull('installment_id')->orWhereNotNull('transfer_date')))
            ->when($to->lt(CarbonImmutable::today()), fn (Builder $query) => $query->whereNull('transfer_date'))
            ->get()
            ->map(fn (TransfersTracking $transfer): array => [
                'key' => 'transfer-'.$transfer->id,
                'kind' => 'transfer',
                'date' => $transfer->scheduled_date,
                'title' => (string) __('dashboard.transfer_from', [
                    'amount' => Number::format((float) $transfer->payment_amount, maxPrecision: 0),
                    'currency' => $transfer->amount_transfered_currency->value,
                    'donor' => $transfer->donorProposal?->donor->name ?? '—',
                ]),
                'context' => (string) __('dashboard.scheduled_transfer'),
                'source' => null,
                'href' => $this->transferHref($transfer),
            ]);

        // Installments still owed by the donor: the schedule, as the agreement page shows it.
        $installments = ! $canViewInstallments ? new Collection : FundingAgreementInstallment::query()
            ->select(['id', 'funding_agreement_id', 'sequence', 'amount', 'currency', 'scheduled_date'])
            ->with(['agreement:id,donor_id,proposal_id,slug', 'agreement.donor:id,name', 'transfers:id,installment_id,payment_amount,amount_transfered_currency,ar_status,transfer_date'])
            ->unpaid()
            ->whereBetween('scheduled_date', $window)
            ->get()
            ->map(fn (FundingAgreementInstallment $installment): array => [
                'key' => 'installment-'.$installment->id,
                'kind' => 'transfer',
                'date' => $installment->scheduled_date,
                'title' => (string) __('dashboard.transfer_from', [
                    'amount' => Number::format($installment->remainingAmount(), maxPrecision: 2),
                    'currency' => $installment->currency->value,
                    'donor' => $installment->agreement?->donor->name ?? '—',
                ]),
                'context' => (string) __('dashboard.installment_number_due', ['number' => $installment->sequence]),
                'source' => null,
                'href' => route('funding-agreements.show', $installment->agreement),
            ]);

        $donorReports = $user->employee_id === null ? new Collection : DonorReport::query()
            ->select(['id', 'donor_proposal_id', 'title', 'due_on'])
            ->with(['donorProposal:id,donor_id', 'donorProposal.donor:id,name'])
            ->where('responsible_employee_id', $employeeId)
            ->whereNull('submitted_on')
            ->whereBetween('due_on', $window)
            ->get()
            ->map(fn (DonorReport $report): array => [
                'key' => 'donor-report-'.$report->id,
                'kind' => 'donor-report',
                'date' => $report->due_on,
                'title' => $report->title,
                'context' => $report->donorProposal?->donor->name ?? '—',
                'source' => null,
                'href' => route('donor-reports.show', $report),
            ]);

        return $tasks
            ->concat($monthlyReports)
            ->concat($reports)
            ->concat($transfers)
            ->concat($installments)
            ->concat($donorReports)
            ->sortBy(fn (array $item): string => $item['date']->toDateString().$item['key'])
            ->values();
    }
}
