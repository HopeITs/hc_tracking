<?php

declare(strict_types=1);

use App\Support\DefaultProgramTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The standard program templates were seeded (2026_12_02_150002) before the
 * MEAL-section bank questions existed (2026_12_02_170002). A migration never
 * runs twice, so this second pass calls the same idempotent
 * DefaultProgramTemplates::ensure(), which adds those questions to every
 * standard template nobody edited since it was seeded, and to its
 * `applied_question_ids`. Skipped under tests like the first seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            DefaultProgramTemplates::ensure();
        }
    }

    /**
     * Takes the MEAL-section questions back off the standard templates that
     * were never edited, and out of their `applied_question_ids`.
     */
    public function down(): void
    {
        $questionIds = DB::table('narrative_questions')
            ->whereIn('text_en', ['Activities implemented this month', 'Accountability and feedback'])
            ->pluck('id')
            ->map(intval(...))
            ->all();

        if ($questionIds === []) {
            return;
        }

        $templates = DB::table('program_templates')
            ->where('name', 'like', '% – standard')
            ->whereColumn('updated_at', 'created_at')
            ->get(['id', 'applied_question_ids']);

        foreach ($templates as $template) {
            DB::table('narrative_question_program_template')
                ->where('program_template_id', $template->id)
                ->whereIn('narrative_question_id', $questionIds)
                ->delete();

            $applied = array_map(intval(...), (array) json_decode((string) $template->applied_question_ids, true));

            DB::table('program_templates')->where('id', $template->id)
                ->update(['applied_question_ids' => json_encode(array_values(array_diff($applied, $questionIds)))]);
        }
    }
};
