<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MonthlyReportStatus;
use App\Enums\ReportTemplateStatus;
use App\Models\MonthlyReport;
use App\Models\ReportTemplate;
use App\Notifications\Alerts\WorkingCalendar;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Runs daily at 05:00 (routes/console.php). Builds the lines of every draft
 * report of the confirmed report templates whose month has reached its first
 * working day and that has no line yet (contracts §13 "Commands", §13.1
 * item 5, Y-03): the current month from its first working day, and any
 * earlier month nobody opened (a missed run, or a month generated after it
 * started), so a started month always carries its lines. The day is counted
 * on the template's working days (MonthlyReportPeriods::workingDaysOf()), or
 * on the global days when it has none. Lines and shares only: no mirror, no
 * actor. A month already built is left to its preparer's Refresh.
 * Idempotent; --dry-run writes nothing.
 */
class PrepareMonthlyReports extends Command
{
    protected $signature = 'monthly-reports:prepare
        {--dry-run : Count the lines without writing anything}';

    protected $description = 'Build the lines of every started monthly report that has none, from its month\'s first working day';

    public function handle(MonthlyReportLineBuilder $builder, WorkingCalendar $calendar): int
    {
        $today = CarbonImmutable::today();
        $dryRun = (bool) $this->option('dry-run');

        $reports = MonthlyReport::query()
            ->whereIn('report_template_id', ReportTemplate::query()->select('id')->where('status', ReportTemplateStatus::Confirmed))
            ->whereDate('period', '<=', $today->toDateString())
            ->where('status', MonthlyReportStatus::Draft)
            ->whereDoesntHave('lines')
            ->with([
                'lines:id,monthly_report_id,library_indicator_id',
                'template',
                'template.program:id,donor_attribution',
                'template.proposals:proposals.id,proposals.name',
            ])
            ->orderBy('report_template_id')
            ->orderBy('period')
            ->get();

        $workingDays = MonthlyReportPeriods::workingDaysOf($reports->pluck('template')->unique('id')->values());

        $reports = $reports->filter(fn (MonthlyReport $report): bool => $calendar
            ->forDays($workingDays[$report->report_template_id] ?? null)
            ->firstWorkingDayOnOrAfter($report->period->startOfMonth())->lessThanOrEqualTo($today));

        foreach ($reports as $report) {
            $template = $report->template;

            $lines = $dryRun
                ? $builder->missingLineCount($template, $builder->templateLines($template), $report->period, $report)
                : $builder->build($report)['lines'];

            $this->line(__('monthly_reports.console.prepare_report_row', ['template' => self::templateLabel($template), 'month' => $report->period->format('Y-m'), 'lines' => $lines]));
        }

        if ($dryRun) {
            $this->info(__('monthly_reports.console.dry_run'));
        }

        return self::SUCCESS;
    }

    /**
     * The template's id and the names of its proposals, joined with " · ".
     * Load `proposals` (id, name) first.
     */
    public static function templateLabel(ReportTemplate $template): string
    {
        return implode(' · ', [(string) $template->id, ...$template->proposals->sortBy('id')->pluck('name')->map(fn (mixed $name): string => (string) $name)->all()]);
    }
}
