<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Models\Activity;
use App\Models\MonthlyReport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The program manager marks an approved report seen ("Seen", Rami's answers,
 * 2026-12-04). Once only; it changes nothing in the report and tells nobody.
 * A second press on a report he already marked returns quietly, like
 * MarkMonthlyReportSeen.
 */
final class MarkMonthlyReportSeenByProgramManager
{
    public function handle(MonthlyReport $report): MonthlyReport
    {
        return DB::transaction(function () use ($report): MonthlyReport {
            $locked = MonthlyReport::query()->with('template')->whereKey($report->id)->lockForUpdate()->firstOrFail();

            // Already seen (a second tab, a double press): nothing to do, as long as he may still act on it.
            if ($locked->program_manager_seen_at !== null) {
                Gate::authorize('addNote', $locked);

                return $locked;
            }

            Gate::authorize('markSeenAsProgramManager', $locked);

            $locked->fill(['program_manager_seen_at' => now(), 'program_manager_seen_by' => (int) Auth::id()]);
            Activity::withoutRecording(fn () => $locked->save());

            return $locked;
        });
    }
}
