<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The common start of every T17A move (AGENT.md §5 concurrency): reload the
 * row with lockForUpdate(), refuse a stale expected status with the stale
 * message, then authorize on the locked row, so the decision is made on the
 * state that will be written. Call inside the action's transaction.
 *
 * The officer approval and the MEAL Manager's return to the officer keep the
 * status `submitted`, so a page also sends the approval step it rendered
 * (stepOf()): a different step (approved or returned meanwhile, or a version
 * sent again since) is stale too.
 */
final class MonthlyReportGuard
{
    /**
     * @param  array<int, mixed>  $extraArguments  further policy arguments after the report
     * @param  string|null  $expectedStep  the stepOf() the page rendered; null skips the check
     */
    public static function lock(MonthlyReport $report, MonthlyReportStatus $expectedStatus, string $ability, array $extraArguments = [], ?string $expectedStep = null): MonthlyReport
    {
        $locked = MonthlyReport::query()->with('template.program:id,donor_attribution')->whereKey($report->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== $expectedStatus || ($expectedStep !== null && $expectedStep !== self::stepOf($locked))) {
            throw ValidationException::withMessages(['status' => __('monthly_reports.stale')]);
        }

        Gate::authorize($ability, [$locked, ...$extraArguments]);

        return $locked;
    }

    /**
     * Where a sent report stands within its status: when it was sent, when
     * the officer approved it and when the MEAL Manager last returned it.
     */
    public static function stepOf(MonthlyReport $report): string
    {
        return implode('|', [
            $report->status->value,
            $report->submitted_at?->getTimestamp() ?? '',
            $report->officer_approved_at?->getTimestamp() ?? '',
            $report->manager_returned_at?->getTimestamp() ?? '',
        ]);
    }
}
