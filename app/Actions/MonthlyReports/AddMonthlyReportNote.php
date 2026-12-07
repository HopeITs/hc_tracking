<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Models\MonthlyReport;
use App\Models\MonthlyReportNote;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The program manager leaves a note on an approved report (Rami's answers,
 * 2026-12-04): 3 to 2000 characters. It changes nothing in the report; the
 * MEAL officer, the MEAL Manager and the center are told
 * (`monthly_report.note_added`). Leaving a note also marks the report seen.
 */
final class AddMonthlyReportNote
{
    /**
     * @throws ValidationException when the note is too short or too long
     */
    public function handle(MonthlyReport $report, string $body): MonthlyReportNote
    {
        $body = trim($body);

        if (mb_strlen($body) < 3 || mb_strlen($body) > 2000) {
            throw ValidationException::withMessages(['body' => __('monthly_reports.approval.note_length')]);
        }

        return DB::transaction(function () use ($report, $body): MonthlyReportNote {
            $locked = MonthlyReport::query()->with('template')->whereKey($report->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('addNote', $locked);

            $note = $locked->notes()->create(['user_id' => Auth::id(), 'body' => $body]);

            if ($locked->program_manager_seen_at === null) {
                $locked->forceFill(['program_manager_seen_at' => now(), 'program_manager_seen_by' => (int) Auth::id()])->saveQuietly();
            }

            $locked->recordActivity('monthly_report.note_added', properties: ['note' => $body]);

            return $note;
        });
    }
}
