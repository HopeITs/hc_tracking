<?php

declare(strict_types=1);

namespace App\Notifications\Alerts;

use App\Enums\NotificationPriority;
use App\Enums\ReportStatus;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Notifications\EmployeeRecipients;
use App\Notifications\RecipientResolver;
use Carbon\CarbonImmutable;

/**
 * Weekly nudges about missing data: running centers with no indicators,
 * approved reports with no files, and (T14) programs with open centers but
 * no program framework, through LogframeGapAlert. Runs on working days only,
 * so each week's nudge lands on its first working day.
 *
 * A center is a **location row** (Y-16, D-93) and its state is read from
 * facts (`running()`, `open()`), so a center past its end simply ended:
 * the old "past its end but still active" nudge has nothing left to find.
 * Two rows may stand at one place (D-77): the ledger's stage carries the
 * place, so the second row of a place finds the week already claimed.
 */
final class DataGapScanner implements Scanner
{
    public function __construct(
        private AlertDispatcher $dispatcher,
        private RecipientResolver $resolver,
        private EmployeeRecipients $employees,
        private WorkingCalendar $calendar,
        private LogframeGapAlert $logframeGaps,
    ) {}

    public function scan(CarbonImmutable $now): int
    {
        if (! $this->calendar->isWorkingDay($now)) {
            return 0;
        }

        $week = $now->format('o-\WW');
        $meal = $this->resolver->usersWithRoles(['MEAL']);
        $sent = 0;

        $running = ProposalLocation::query()
            ->notPaused()
            ->running($now->startOfDay())
            ->doesntHave('indicators')
            ->with(['centers', 'city:id,name_en,name_ar', 'program:id', 'proposal:id,name'])
            ->get(['id', 'proposal_id', 'city_id', 'city_wide', 'program_id', 'responsible_employee_id']);

        $owners = $this->employees->usersFor($running->pluck('responsible_employee_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all());

        foreach ($running as $row) {
            $owner = array_filter([$owners[(int) $row->responsible_employee_id] ?? null]);
            $place = $row->place()->key();
            $payload = $this->dispatcher->payload('locations', NotificationPriority::Info, 'notifications.alerts.data_gap.no_indicators', ['subject' => $row->headline()], 'proposal_location', $row->id);
            $sent += $this->dispatcher->send('data_gap', "no_indicators:{$place}:{$week}", $payload, $owner, $meal);
        }

        $reports = Report::query()->where('status', ReportStatus::Approved->value)->whereNull('monthly_report_id')->doesntHave('files')->get(['id', 'user_id', 'plan_indicator_id']);

        foreach ($reports as $report) {
            $payload = $this->dispatcher->payload('reports', NotificationPriority::Info, 'notifications.alerts.data_gap.report_without_files', ['subject' => $report->activityLabel()], 'report', $report->id);
            $sent += $this->dispatcher->send('data_gap', "report_without_files:{$week}", $payload, [$report->user_id]);
        }

        $sent += $this->logframeGaps->notify($this->programsWithOpenCenters());

        return $sent;
    }

    /**
     * Programs that hold at least one open center (not stopped, not ended,
     * its proposal not rejected), for the logframe rule (T14).
     *
     * @return list<int>
     */
    private function programsWithOpenCenters(): array
    {
        return array_values(ProposalLocation::query()
            ->notPaused()
            ->open()
            ->whereNotNull('program_id')
            ->distinct()
            ->pluck('program_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }
}
