<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\ProgramTemplate;
use App\Models\ProgramTemplateField;
use App\Support\ExtraFieldInput;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager adds or edits an extra field of a program template. A real
 * change marks the template `has_unapplied_changes`, so the page asks whether
 * to carry it to the running report templates (ApplyProgramTemplate); running
 * templates already holding a copy are not edited by it.
 */
final class SaveProgramTemplateField
{
    /**
     * @param  array<string, mixed>  $data  label_en, label_ar, type, options (list), is_required, frequency
     *
     * @throws ModelNotFoundException<ProgramTemplateField> when the field is not on this template
     * @throws ValidationException
     */
    public function handle(ProgramTemplate $programTemplate, ?int $fieldId, array $data): ProgramTemplateField
    {
        Gate::authorize('manage', $programTemplate);

        $validated = ExtraFieldInput::validate($data);

        return DB::transaction(function () use ($programTemplate, $fieldId, $validated): ProgramTemplateField {
            $locked = ProgramTemplate::query()->lockForUpdate()->findOrFail($programTemplate->id);

            $field = $fieldId === null
                ? new ProgramTemplateField
                : $locked->fields()->whereKey($fieldId)->firstOrFail();

            $field->fill($validated);

            if (! $field->exists) {
                $field->forceFill([
                    'program_template_id' => $locked->id,
                    'sort_order' => (int) $locked->fields()->where('frequency', $validated['frequency'])->max('sort_order') + 1,
                ]);
            }

            if ($field->isDirty()) {
                $field->save();
                $locked->forceFill(['has_unapplied_changes' => true])->save();
                $programTemplate->forceFill(['has_unapplied_changes' => true]);
            }

            return $field;
        });
    }
}
