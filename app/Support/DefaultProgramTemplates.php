<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The starting program templates of the Library (Task 1.8): one
 * "<Program name> – standard" template per active program that has none yet,
 * holding the library indicators of the program's own framework (results with
 * a program and no proposal) and every active bank question in bank order.
 * Shared by the data migration and any seeder; idempotent. Query builder
 * only: no model events and no activity.
 */
final class DefaultProgramTemplates
{
    /**
     * Create the missing standard templates.
     *
     * @return int how many templates were created
     */
    public static function ensure(): int
    {
        return DB::transaction(function (): int {
            $created = 0;
            $now = now();
            $questionIds = DB::table('narrative_questions')
                ->where('is_active', true)
                ->orderBy('frequency')->orderBy('sort_order')->orderBy('id')
                ->pluck('id');

            $programs = DB::table('programs')->where('is_active', true)->orderBy('id')->get(['id', 'name_en', 'name_ar']);

            foreach ($programs as $program) {
                if (DB::table('program_templates')->where('program_id', $program->id)->exists()) {
                    continue;
                }

                $label = ($program->name_en !== '' ? $program->name_en : (string) $program->name_ar).' – standard';
                $templateId = DB::table('program_templates')->insertGetId([
                    'program_id' => $program->id,
                    'name' => mb_substr($label, 0, 150),
                    'has_unapplied_changes' => false,
                    'applied_question_ids' => json_encode($questionIds->map(intval(...))->sort()->values()->all()),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $indicators = DB::table('indicators')
                    ->join('results', 'results.id', '=', 'indicators.result_id')
                    ->join('library_indicators', 'library_indicators.id', '=', 'indicators.library_indicator_id')
                    ->where('results.program_id', $program->id)
                    ->whereNull('results.proposal_id')
                    ->groupBy('library_indicators.id', 'library_indicators.collected_by')
                    ->orderBy('library_indicators.id')
                    ->get(['library_indicators.id', 'library_indicators.collected_by']);

                foreach ($indicators as $indicator) {
                    DB::table('library_indicator_program_template')->insert([
                        'library_indicator_id' => $indicator->id,
                        'program_template_id' => $templateId,
                        'entered_by' => $indicator->collected_by,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                foreach ($questionIds as $position => $questionId) {
                    DB::table('narrative_question_program_template')->insert([
                        'narrative_question_id' => $questionId,
                        'program_template_id' => $templateId,
                        'sort_order' => $position + 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $created++;
            }

            self::addMealSectionQuestions($now);

            return $created;
        });
    }

    /**
     * The MEAL-section bank questions ("Activities implemented this month",
     * "Accountability and feedback") arrive in a later migration than the
     * first standard templates, so those templates are given them here: added
     * after their last question and to `applied_question_ids` (the running
     * report templates keep what they copied). Only a standard template nobody
     * saved since it was seeded (`updated_at` = `created_at`) is touched; one
     * the MEAL Manager edited is left as it is. Idempotent.
     */
    private static function addMealSectionQuestions(CarbonInterface $now): void
    {
        $texts = array_merge(...array_map(
            fn (array $default): array => [$default['text_ar'], $default['text_en']],
            array_values(array_filter(DefaultNarrativeQuestions::all(), fn (array $default): bool => isset($default['answered_by']))),
        ));

        $questionIds = DB::table('narrative_questions')
            ->where('is_active', true)
            ->where(fn ($text) => $text->whereIn('text_ar', $texts)->orWhereIn('text_en', $texts))
            ->orderBy('sort_order')->orderBy('id')
            ->pluck('id')
            ->map(intval(...))
            ->all();

        if ($questionIds === []) {
            return;
        }

        $templates = DB::table('program_templates')
            ->where('name', 'like', '% – standard')
            ->whereColumn('updated_at', 'created_at')
            ->orderBy('id')
            ->get(['id', 'applied_question_ids']);

        foreach ($templates as $template) {
            $asked = DB::table('narrative_question_program_template')->where('program_template_id', $template->id);
            $missing = array_values(array_diff($questionIds, (clone $asked)->pluck('narrative_question_id')->map(intval(...))->all()));

            if ($missing === []) {
                continue;
            }

            $position = (int) (clone $asked)->max('sort_order');

            foreach ($missing as $questionId) {
                DB::table('narrative_question_program_template')->insert([
                    'narrative_question_id' => $questionId,
                    'program_template_id' => $template->id,
                    'sort_order' => ++$position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $applied = array_map(intval(...), (array) json_decode((string) $template->applied_question_ids, true));
            $applied = array_values(array_unique([...$applied, ...$missing]));
            sort($applied);

            DB::table('program_templates')->where('id', $template->id)->update(['applied_question_ids' => json_encode($applied)]);
        }
    }
}
