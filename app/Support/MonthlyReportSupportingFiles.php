<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\EvidenceType;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFile;
use Illuminate\Support\Collection;

/**
 * What a monthly report still owes as supporting files (Report Template
 * Builder, Task 2.4): at least one file for the whole report, and one of each
 * active kind its template marks required (a deactivated kind can no longer
 * be attached, so it is ignored). An optional kind is asked but never owed
 * (Rami's notes, 2026-12-04). A file counts when it belongs to the report
 * itself or to one of its indicator lines (a draft that attached files per
 * line before keeps its work); a file of an activity entry does not, since
 * that one proves the activity. Shared by SubmitMonthlyReport and the page.
 */
final class MonthlyReportSupportingFiles
{
    /**
     * @param  Collection<int, MonthlyReportFile>  $files  the report's files, each with `monthly_report_activity_entry_id` and `evidence_type_id`
     * @return array{asked: Collection<int, EvidenceType>, required: Collection<int, EvidenceType>, missing: Collection<int, EvidenceType>, settings: array<int, array{is_required: bool, instruction: string|null}>, hasFile: bool}
     */
    public static function status(MonthlyReport $report, Collection $files): array
    {
        $counted = $files->whereNull('monthly_report_activity_entry_id');
        $attachedKinds = $counted->pluck('evidence_type_id')->unique();

        /** @var Collection<int, EvidenceType> $asked */
        $asked = $report->template->requiredFileTypes()->active()->orderBy('evidence_types.sort_order')->orderBy('evidence_types.id')->get(['evidence_types.id', 'evidence_types.name_ar', 'evidence_types.name_en']);
        $settings = $report->template->fileKindSettings();
        $required = $asked->filter(fn (EvidenceType $type): bool => $settings[$type->id]['is_required'] ?? true)->values();

        return [
            'asked' => $asked,
            'required' => $required,
            'missing' => $required->reject(fn (EvidenceType $type): bool => $attachedKinds->contains($type->id))->values(),
            'settings' => $settings,
            'hasFile' => $counted->isNotEmpty(),
        ];
    }
}
