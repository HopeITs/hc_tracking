<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFile;
use App\Support\MonthlyReportGuard;
use App\Support\StoredFiles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Delete a draft that was never submitted and has no reopen request
 * (contracts §13). Its lines and mirrors go with it; its evidence files
 * leave the disk after commit. Reopen requests are never deleted.
 *
 * A month that has started and has lines is never deleted (refusal()):
 * deleting it would let its preparer skip a month that must be reported,
 * since sequencing reads the months that exist (user decision, 2026-12-09).
 */
final class DeleteMonthlyReport
{
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus): void
    {
        DB::transaction(function () use ($report, $expectedStatus): void {
            // The policy's delete also refuses a started month with lines;
            // say why first, so an old page's Delete gets the reason rather
            // than "not allowed". Checked again on the locked row below.
            if ($report->status === $expectedStatus && $report->submitted_at === null && Gate::allows('update', $report)
                && ($early = self::refusal($report)) !== null) {
                throw ValidationException::withMessages(['status' => $early]);
            }

            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'delete');

            if ($locked->reopenRequests()->exists()) {
                throw ValidationException::withMessages(['status' => __('monthly_reports.cannot_delete')]);
            }

            $refusal = self::refusal($locked);

            if ($refusal !== null) {
                throw ValidationException::withMessages(['status' => $refusal]);
            }

            $stored = $locked->files()->get(['disk', 'path'])->map(fn (MonthlyReportFile $file): array => ['disk' => $file->disk, 'path' => $file->path])->all();
            $locked->delete();

            DB::afterCommit(function () use ($stored, $locked): void {
                foreach ($stored as $file) {
                    StoredFiles::forget($file['disk'], $file['path'], 'monthly report file', ['monthly_report_id' => $locked->id]);
                }
            });
        });
    }

    /**
     * Why the report may not be deleted, beyond the policy and reopen
     * requests, or null when it may: its month has started and it has lines.
     * One query; for pages that hide the Delete button too.
     */
    public static function refusal(MonthlyReport $report): ?string
    {
        if ($report->period->startOfMonth()->greaterThan(CarbonImmutable::today()) || ! $report->lines()->exists()) {
            return null;
        }

        return __('monthly_reports.cannot_delete_started');
    }
}
