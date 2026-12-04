<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Models\EvidenceType;
use App\Models\ReportTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager chooses the kinds of supporting file the monthly reports
 * of one report template ask for, whether each is required or optional, and
 * a short note telling the center what to attach (Rami's notes, 2026-12-04).
 * At least one kind stays; a kind is an active evidence type or one already
 * chosen (so a switched off kind can be unticked). A kind with no setting
 * sent is required with no note.
 */
final class SaveReportTemplateFileTypes
{
    /**
     * @param  list<int>  $evidenceTypeIds
     * @param  array<int, array{is_required?: bool, instruction?: string|null}>  $settings  by evidence type id
     * @return bool whether anything changed
     *
     * @throws ValidationException
     */
    public function handle(ReportTemplate $template, array $evidenceTypeIds, array $settings = []): bool
    {
        Gate::authorize('manage', $template);

        $ids = array_values(array_unique(array_map(intval(...), $evidenceTypeIds)));

        if ($ids === []) {
            throw ValidationException::withMessages(['file_types' => __('program_templates.show.supporting_files_keep_one')]);
        }

        $pivots = [];

        foreach ($ids as $id) {
            $instruction = trim((string) ($settings[$id]['instruction'] ?? ''));

            if (mb_strlen($instruction) > 255) {
                throw ValidationException::withMessages(['file_types' => __('report_templates.files.instruction_too_long')]);
            }

            $pivots[$id] = ['is_required' => (bool) ($settings[$id]['is_required'] ?? true), 'instruction' => $instruction === '' ? null : $instruction];
        }

        return DB::transaction(function () use ($template, $ids, $pivots): bool {
            $locked = ReportTemplate::query()->lockForUpdate()->findOrFail($template->id);
            $stored = $locked->fileKindSettings();
            $current = array_keys($stored);
            $allowed = EvidenceType::query()->where(fn ($query) => $query->active()->orWhereIn('id', $current))->whereIn('id', $ids)->pluck('id')->map(intval(...))->all();

            if (count($allowed) !== count($ids)) {
                throw ValidationException::withMessages(['file_types' => __('monthly_reports.evidence_type_inactive')]);
            }

            ksort($stored);
            ksort($pivots);

            if ($stored === $pivots) {
                return false;
            }

            $locked->requiredFileTypes()->sync($pivots);

            return true;
        });
    }
}
