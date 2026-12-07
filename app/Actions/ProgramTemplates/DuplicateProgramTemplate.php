<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\ProgramTemplate;
use App\Models\ProgramTemplateField;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The MEAL Manager copies a program template with its indicators, who enters
 * each, its questions, its extra fields, its supporting-file kinds and its
 * beneficiaries settings. The copy has nothing unapplied and no running
 * report templates.
 */
final class DuplicateProgramTemplate
{
    public function handle(ProgramTemplate $programTemplate): ProgramTemplate
    {
        Gate::authorize('manage', $programTemplate);

        return DB::transaction(function () use ($programTemplate): ProgramTemplate {
            $copy = ProgramTemplate::query()->create([
                'program_id' => $programTemplate->program_id,
                'name' => Str::limit(__('program_templates.copy_name', ['name' => $programTemplate->name]), 150, ''),
            ]);

            $copy->indicators()->sync(array_map(fn (string $enteredBy): array => ['entered_by' => $enteredBy], $programTemplate->enteredByIndicator()));

            $positions = $programTemplate->questionPositions();
            $questionIds = array_keys($positions);
            sort($questionIds);

            $copy->forceFill([
                'applied_question_ids' => $questionIds,
                'tracks_people_reached' => $programTemplate->tracks_people_reached,
                'splits_by_age' => $programTemplate->splits_by_age,
                'age_groups' => $programTemplate->age_groups,
            ])->save();

            $copy->questions()->sync(array_map(fn (int $position): array => ['sort_order' => $position], $positions));

            $copy->requiredFileTypes()->sync($programTemplate->requiredFileTypes()->pluck('evidence_types.id')->all());

            foreach ($programTemplate->fields()->get() as $field) {
                $this->copyField($field, $copy);
            }

            return $copy;
        });
    }

    /**
     * A copy of the field on the new program template, same values and place.
     */
    private function copyField(ProgramTemplateField $field, ProgramTemplate $copy): void
    {
        $clone = new ProgramTemplateField([
            'label_en' => $field->label_en,
            'label_ar' => $field->label_ar,
            'type' => $field->type,
            'options' => $field->options,
            'is_required' => $field->is_required,
            'frequency' => $field->frequency,
            'sort_order' => $field->sort_order,
        ]);
        $clone->program_template_id = $copy->id;
        $clone->save();
    }
}
