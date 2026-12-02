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
 * of one report template must include. At least one kind stays; a kind is an
 * active evidence type or one already chosen (so a switched off kind can be
 * unticked).
 */
final class SaveReportTemplateFileTypes
{
    /**
     * @param  list<int>  $evidenceTypeIds
     * @return bool whether anything changed
     *
     * @throws ValidationException
     */
    public function handle(ReportTemplate $template, array $evidenceTypeIds): bool
    {
        Gate::authorize('manage', $template);

        $ids = array_values(array_unique(array_map(intval(...), $evidenceTypeIds)));

        if ($ids === []) {
            throw ValidationException::withMessages(['file_types' => __('program_templates.show.supporting_files_keep_one')]);
        }

        return DB::transaction(function () use ($template, $ids): bool {
            $locked = ReportTemplate::query()->lockForUpdate()->findOrFail($template->id);
            $current = $locked->requiredFileTypes()->pluck('evidence_types.id')->map(intval(...))->all();
            $allowed = EvidenceType::query()->where(fn ($query) => $query->active()->orWhereIn('id', $current))->whereIn('id', $ids)->pluck('id')->map(intval(...))->all();

            if (count($allowed) !== count($ids)) {
                throw ValidationException::withMessages(['file_types' => __('monthly_reports.evidence_type_inactive')]);
            }

            $changes = $locked->requiredFileTypes()->sync($ids);

            return $changes['attached'] !== [] || $changes['detached'] !== [];
        });
    }
}
