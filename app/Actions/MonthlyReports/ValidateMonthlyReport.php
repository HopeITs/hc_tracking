<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Support\MonthlyReportActivityStatuses;
use App\Support\MonthlyReportGuard;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportMirrors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The final approval of a sent report (contracts §13 Workflow, D-07, D-48a):
 * the MEAL Manager's once the officer approved it, or the officer-and-manager
 * approval in one where the MEAL Manager is the place's officer (Rami's
 * answers, 2026-12-04; MonthlyReportPolicy::validate). Its figures now count. Refused while a MEAL line is neither filled nor marked
 * Not measured, or while a MEAL question has no answer (the MEAL section). Mirrors move to `approved` and the activity statuses the
 * report confirms are written (slice 4).
 */
final class ValidateMonthlyReport
{
    public function __construct(
        private MonthlyReportMirrors $mirrors,
        private MonthlyReportActivityStatuses $activityStatuses,
    ) {}

    /**
     * @param  string|null  $expectedStep  the MonthlyReportGuard::stepOf() the page rendered
     */
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus, ?string $expectedStep = null): MonthlyReport
    {
        return DB::transaction(function () use ($report, $expectedStatus, $expectedStep): MonthlyReport {
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'validate', expectedStep: $expectedStep);
            self::ensureMealPartDone($locked);

            $previous = $this->activityStatuses->confirm($locked);

            $locked->fill([
                'status' => MonthlyReportStatus::Validated,
                'validated_at' => now(),
                'validated_by' => (int) Auth::id(),
            ]);

            Activity::withoutRecording(fn () => $locked->save());
            $locked->recordActivity('monthly_report.validated', ['status' => [MonthlyReportStatus::Submitted->value, MonthlyReportStatus::Validated->value]], ['activity_statuses' => $previous]);

            $this->mirrors->moveTo($locked, $locked->submitted_at === null ? null : CarbonImmutable::parse($locked->submitted_at));

            return $locked;
        });
    }

    /**
     * The MEAL part is done: every MEAL line filled or marked Not measured,
     * and every MEAL question answered. Checked by the officer's approval and
     * again by the final one.
     *
     * @throws ValidationException
     */
    public static function ensureMealPartDone(MonthlyReport $report): void
    {
        $attribution = MonthlyReportLineBuilder::attributionOf($report->template);
        $pending = $report->lines()
            ->where('entered_by', IndicatorCollector::Meal->value)
            ->with(['libraryIndicator', 'shares'])
            ->get()
            ->contains(fn (MonthlyReportLine $line): bool => ! SubmitMonthlyReport::isFilled($line, $attribution));

        if ($pending) {
            throw ValidationException::withMessages(['lines' => __('monthly_reports.meal_lines_pending')]);
        }

        if (SaveMonthlyReportAnswers::unansweredMealSlots($report)->isNotEmpty()) {
            throw ValidationException::withMessages(['answers' => __('monthly_reports.meal_section_required')]);
        }
    }
}
