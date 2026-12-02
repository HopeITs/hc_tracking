<?php

declare(strict_types=1);

namespace App\Actions\ProgramTemplates;

use App\Enums\IndicatorCollector;
use App\Models\LibraryIndicator;
use App\Models\NarrativeQuestion;
use App\Models\ProgramTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager sets which library indicators (and who enters each) and
 * which bank questions a program template holds. A real change marks the
 * template `has_unapplied_changes`, so the page asks whether to carry it to
 * the running report templates (ApplyProgramTemplate).
 */
final class UpdateProgramTemplateChoices
{
    /**
     * @param  array<int, string>  $indicators  library indicator id => who enters it (an IndicatorCollector value)
     * @param  list<int>  $questionIds  bank question ids, in the order they are asked
     * @return bool whether anything changed
     *
     * @throws ValidationException
     */
    public function handle(ProgramTemplate $programTemplate, array $indicators, array $questionIds): bool
    {
        Gate::authorize('manage', $programTemplate);

        $questionIds = array_values(array_unique(array_map(intval(...), $questionIds)));

        Validator::make(
            ['indicators' => $indicators, 'questions' => $questionIds],
            [
                'indicators' => ['array'],
                'indicators.*' => ['required', Rule::in(IndicatorCollector::values())],
                'questions.*' => ['integer'],
            ],
        )->validate();

        $indicatorIds = array_map(intval(...), array_keys($indicators));
        $alreadyIndicators = $programTemplate->indicators()->pluck('library_indicators.id')->all();
        $alreadyQuestions = $programTemplate->questions()->pluck('narrative_questions.id')->all();

        $validIndicators = LibraryIndicator::query()->whereKey($indicatorIds)
            ->where(fn ($query) => $query->whereKey($alreadyIndicators)->orWhere(fn ($new) => $new->where('is_active', true)->where(fn ($program) => $program->whereNull('program_id')->orWhere('program_id', $programTemplate->program_id))))
            ->pluck('id')->all();
        $validQuestions = NarrativeQuestion::query()->whereKey($questionIds)
            ->where(fn ($query) => $query->whereKey($alreadyQuestions)->orWhere('is_active', true))
            ->pluck('id')->all();

        if (count($validIndicators) !== count($indicatorIds) || count($validQuestions) !== count($questionIds)) {
            throw ValidationException::withMessages(['choices' => __('report_templates.stale')]);
        }

        return DB::transaction(function () use ($programTemplate, $indicators, $questionIds): bool {
            $locked = ProgramTemplate::query()->lockForUpdate()->findOrFail($programTemplate->id);

            $currentIndicators = $locked->enteredByIndicator();
            $currentQuestions = $locked->questions()->pluck('narrative_questions.id')->map(intval(...))->all();

            $wantedIndicators = [];

            foreach ($indicators as $id => $enteredBy) {
                $wantedIndicators[(int) $id] = $enteredBy;
            }

            ksort($wantedIndicators);
            ksort($currentIndicators);

            if ($wantedIndicators === $currentIndicators && $questionIds === $currentQuestions) {
                return false;
            }

            $locked->indicators()->sync(array_map(fn (string $enteredBy): array => ['entered_by' => $enteredBy], $wantedIndicators));
            $locked->questions()->sync(collect($questionIds)->mapWithKeys(fn (int $id, int $position): array => [$id => ['sort_order' => $position + 1]])->all());
            $locked->forceFill(['has_unapplied_changes' => true])->save();

            $programTemplate->forceFill(['has_unapplied_changes' => true]);

            return true;
        });
    }
}
