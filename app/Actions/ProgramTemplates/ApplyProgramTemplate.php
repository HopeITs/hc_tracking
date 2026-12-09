<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Models\NarrativeQuestion;
use App\Models\ProgramTemplate;
use App\Models\ProgramTemplateField;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateQuestion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * After editing a program template the MEAL Manager chooses who gets the
 * change: new report templates only (they copy the program template when
 * made, so nothing is touched now) or the new ones and the running ones.
 *
 * For the running ones only the CHANGES since the last carry are applied
 * (`applied_question_ids`, the choices as of then): a question chosen since is
 * added as a copy, or switched back on; a question dropped since is switched
 * off, never deleted, so its answers stay. A chosen question switched off in
 * the bank is not carried (as new templates skip it) and stays out of the
 * snapshot, so it is carried once it is switched back on. Every other
 * question of a report template (its own, or a bank question added to it
 * directly) is left alone. The beneficiaries settings (people reached row,
 * age split, age groups) are copied whole to every running one, and so are
 * the extra fields (see carryFields()) and the supporting-file kinds, unless
 * the program template has none (a report template always keeps at least
 * one kind). Each template that changed records `report_template.program_template_applied`,
 * which notifies the Q7 list. Choosing "new only" clears the flag but keeps
 * the snapshot, so a later "running" carries those changes too.
 */
final class ApplyProgramTemplate
{
    /**
     * @return int how many running report templates changed
     */
    public function handle(ProgramTemplate $programTemplate, bool $toRunning): int
    {
        Gate::authorize('manage', $programTemplate);

        return DB::transaction(function () use ($programTemplate, $toRunning): int {
            $touched = 0;

            if ($toRunning) {
                $chosen = $programTemplate->questions()->get()->keyBy('id');
                $chosenFields = $programTemplate->fields()->get()->keyBy('id');
                $applied = array_map(intval(...), $programTemplate->applied_question_ids ?? []);
                $newlyChosen = array_filter($chosen->all(), fn (NarrativeQuestion $question): bool => $question->is_active && ! in_array($question->id, $applied, true));
                $dropped = array_values(array_diff($applied, $chosen->keys()->all()));
                $carried = $chosen->keys()->map(intval(...))->filter(fn (int $id): bool => in_array($id, $applied, true) || array_key_exists($id, $newlyChosen));
                $fileTypeIds = array_values(array_map(intval(...), $programTemplate->requiredFileTypes()->pluck('evidence_types.id')->all()));

                foreach ($programTemplate->reportTemplates()->orderBy('id')->lockForUpdate()->get() as $template) {
                    $changes = $this->carry($template, $newlyChosen, $dropped);
                    $settingsChanged = $this->copyBeneficiarySettings($programTemplate, $template);
                    $settingsChanged = $this->copyFileTypes($fileTypeIds, $template) || $settingsChanged;
                    $fieldChanges = $this->carryFields($template, $chosenFields);

                    if ($settingsChanged || $fieldChanges !== [] || $changes['added'] + $changes['switched_on'] + $changes['switched_off'] > 0) {
                        $touched++;

                        $template->recordActivity('report_template.program_template_applied', properties: [
                            'program_template_id' => $programTemplate->id,
                            'program_template' => $programTemplate->name,
                            ...$changes,
                            ...$fieldChanges,
                        ]);
                    }
                }

                $programTemplate->forceFill(['applied_question_ids' => $carried->sort()->values()->all()]);
            }

            $programTemplate->forceFill(['has_unapplied_changes' => false])->save();

            return $touched;
        });
    }

    /**
     * The extra fields: a program template field the report template has no
     * copy of (by `source_field_id`) is copied; a copy whose program template
     * field is gone is removed (a confirmed template marks `removed_from`, a
     * pending one deletes it unless it holds values). A copy the MEAL Manager
     * removed by hand is not brought back, and every other field is left alone.
     *
     * @param  Collection<int, ProgramTemplateField>  $chosen  the program template's fields by id
     * @return array{fields_added?: int, fields_removed?: int}
     */
    private function carryFields(ReportTemplate $template, Collection $chosen): array
    {
        $existing = $template->fields()->whereNotNull('source_field_id')->lockForUpdate()->get()->keyBy('source_field_id');
        $added = 0;
        $removed = 0;

        foreach ($existing as $sourceId => $field) {
            if ($field->removed_from !== null || $chosen->has($sourceId)) {
                continue;
            }

            if ($template->isConfirmed() || $field->values()->exists()) {
                $field->forceFill(['removed_from' => now()->startOfMonth()->toDateString()])->save();
            } else {
                $field->delete();
            }

            $removed++;
        }

        foreach ($chosen as $id => $source) {
            if (! $existing->has($id)) {
                ReportTemplateField::copiedFrom($source, $template)->save();
                $added++;
            }
        }

        return array_filter(['fields_added' => $added, 'fields_removed' => $removed]);
    }

    /**
     * Give a running report template the program template's supporting-file
     * kinds. A program template with no kind gives nothing, so the report
     * template keeps its own (it always asks at least one).
     *
     * @param  list<int>  $fileTypeIds  the program template's kinds, read once for every template
     * @return bool whether any kind was added or removed
     */
    private function copyFileTypes(array $fileTypeIds, ReportTemplate $template): bool
    {
        if ($fileTypeIds === []) {
            return false;
        }

        $changes = $template->requiredFileTypes()->sync($fileTypeIds);

        return $changes['attached'] !== [] || $changes['detached'] !== [];
    }

    /**
     * Give a running report template the program template's beneficiaries settings.
     *
     * @return bool whether any of them changed
     */
    private function copyBeneficiarySettings(ProgramTemplate $programTemplate, ReportTemplate $template): bool
    {
        $template->forceFill([
            'tracks_people_reached' => $programTemplate->tracks_people_reached,
            'splits_by_age' => $programTemplate->splits_by_age,
            'age_groups' => $programTemplate->age_groups,
        ]);

        if (! $template->isDirty()) {
            return false;
        }

        $template->save();

        return true;
    }

    /**
     * @param  array<int, NarrativeQuestion>  $newlyChosen  bank question id => question
     * @param  list<int>  $dropped  bank question ids no longer chosen
     * @return array{added: int, switched_on: int, switched_off: int}
     */
    private function carry(ReportTemplate $template, array $newlyChosen, array $dropped): array
    {
        $existing = $template->questions()->whereNotNull('narrative_question_id')->lockForUpdate()->get()->keyBy('narrative_question_id');
        $lastPosition = $newlyChosen === [] ? [] : array_map(intval(...), $template->questions()->toBase()
            ->groupBy('frequency')
            ->selectRaw('frequency, MAX(sort_order) as last_position')
            ->pluck('last_position', 'frequency')
            ->all());
        $added = 0;
        $switchedOn = 0;
        $switchedOff = 0;

        foreach ($dropped as $bankId) {
            $question = $existing->get($bankId);

            if ($question !== null && $question->is_active) {
                $question->forceFill(['is_active' => false])->save();
                $switchedOff++;
            }
        }

        foreach ($newlyChosen as $bankId => $bankQuestion) {
            $question = $existing->get($bankId);

            if ($question === null) {
                $frequency = $bankQuestion->frequency->value;
                $lastPosition[$frequency] = ($lastPosition[$frequency] ?? 0) + 1;
                $copy = new ReportTemplateQuestion([
                    'narrative_question_id' => $bankQuestion->id,
                    'text_ar' => $bankQuestion->text_ar,
                    'text_en' => $bankQuestion->text_en,
                    'frequency' => $bankQuestion->frequency,
                    'answered_by' => $bankQuestion->answered_by,
                    'sort_order' => $lastPosition[$frequency],
                ]);
                $copy->report_template_id = $template->id;
                $copy->save();
                $added++;
            } elseif (! $question->is_active) {
                $question->forceFill(['is_active' => true])->save();
                $switchedOn++;
            }
        }

        return ['added' => $added, 'switched_on' => $switchedOn, 'switched_off' => $switchedOff];
    }
}
