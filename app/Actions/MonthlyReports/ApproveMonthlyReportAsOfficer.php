<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MonthlyReport;
use App\Support\MonthlyReportGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL officer's approval of a sent report (Rami's answers, 2026-12-04):
 * his MEAL part must be done, and the report then waits for the MEAL
 * Manager's final approval. It stays `submitted` (its figures count only
 * after the final approval); `officer_approved_*` marks the step, and the
 * MEAL Manager is told (`monthly_report.officer_approved`).
 */
final class ApproveMonthlyReportAsOfficer
{
    /**
     * @param  string|null  $expectedStep  the MonthlyReportGuard::stepOf() the page rendered
     *
     * @throws ValidationException when the MEAL part is not done or the report changed meanwhile
     */
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus, ?string $expectedStep = null): MonthlyReport
    {
        return DB::transaction(function () use ($report, $expectedStatus, $expectedStep): MonthlyReport {
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'approveAsOfficer', expectedStep: $expectedStep);

            ValidateMonthlyReport::ensureMealPartDone($locked);

            $locked->fill(['officer_approved_at' => now(), 'officer_approved_by' => (int) Auth::id()]);
            Activity::withoutRecording(fn () => $locked->save());
            $locked->recordActivity('monthly_report.officer_approved');

            return $locked;
        });
    }
}
