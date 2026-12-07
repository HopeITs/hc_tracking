<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\EvidenceType;
use App\Models\ProgramTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager chooses the kinds of supporting file the monthly reports
 * of a program template must include. At least one kind stays; a kind is an
 * active evidence type (or one already chosen). A real change marks the
 * template `has_unapplied_changes`, so the page asks who gets it.
 */
final class SaveProgramTemplateFileTypes
{
    /**
     * @param  list<int>  $evidenceTypeIds
     * @return bool whether anything changed
     *
     * @throws ValidationException
     */
    public function handle(ProgramTemplate $programTemplate, array $evidenceTypeIds): bool
    {
        Gate::authorize('manage', $programTemplate);

        $ids = array_values(array_unique(array_map(intval(...), $evidenceTypeIds)));

        if ($ids === []) {
            throw ValidationException::withMessages(['file_types' => __('program_templates.show.supporting_files_keep_one')]);
        }

        return DB::transaction(function () use ($programTemplate, $ids): bool {
            $locked = ProgramTemplate::query()->lockForUpdate()->findOrFail($programTemplate->id);
            $current = $locked->requiredFileTypes()->pluck('evidence_types.id')->map(intval(...))->all();
            $allowed = EvidenceType::query()->where(fn ($query) => $query->active()->orWhereIn('id', $current))->whereIn('id', $ids)->pluck('id')->map(intval(...))->all();

            if (count($allowed) !== count($ids)) {
                throw ValidationException::withMessages(['file_types' => __('monthly_reports.evidence_type_inactive')]);
            }

            $changes = $locked->requiredFileTypes()->sync($ids);

            if ($changes['attached'] === [] && $changes['detached'] === []) {
                return false;
            }

            $locked->forceFill(['has_unapplied_changes' => true])->save();
            $programTemplate->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }
}
