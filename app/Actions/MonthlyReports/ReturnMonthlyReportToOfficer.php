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
 * The MEAL Manager sends an officer-approved report back to the MEAL officer
 * with a note of at least 10 characters (Rami's answers, 2026-12-04). The
 * officer fixes his MEAL part, or returns the report on to the center. The
 * report stays `submitted`; the officer is told
 * (`monthly_report.returned_to_officer`).
 */
final class ReturnMonthlyReportToOfficer
{
    /**
     * @param  string|null  $expectedStep  the MonthlyReportGuard::stepOf() the page rendered
     *
     * @throws ValidationException when the note is too short or the report changed meanwhile
     */
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus, string $reason, ?string $expectedStep = null): MonthlyReport
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => __('monthly_reports.reason_min')]);
        }

        return DB::transaction(function () use ($report, $expectedStatus, $reason, $expectedStep): MonthlyReport {
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'returnToOfficer', expectedStep: $expectedStep);

            $locked->fill([
                'officer_approved_at' => null,
                'officer_approved_by' => null,
                'manager_returned_at' => now(),
                'manager_returned_by' => (int) Auth::id(),
                'manager_return_reason' => $reason,
            ]);
            Activity::withoutRecording(fn () => $locked->save());
            $locked->recordActivity('monthly_report.returned_to_officer', properties: ['reason' => $reason]);

            return $locked;
        });
    }
}
