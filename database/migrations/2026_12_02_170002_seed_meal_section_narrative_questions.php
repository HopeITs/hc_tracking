<?php

declare(strict_types=1);

use App\Support\DefaultNarrativeQuestions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The MEAL Manager's two bank questions, added to a bank that already ran
 * the first seed (a migration never runs twice, so this second pass calls
 * the same idempotent DefaultNarrativeQuestions::ensure()). The test suite
 * migrates a fresh database per test and asserts on question lists, so it
 * skips the insert.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            DefaultNarrativeQuestions::ensure();
        }
    }

    /**
     * Removes only the two questions no template copied.
     */
    public function down(): void
    {
        DB::table('narrative_questions')
            ->whereIn('text_ar', ['الأنشطة المنفذة خلال هذا الشهر', 'المساءلة والتغذية الراجعة'])
            ->when(Schema::hasTable('report_template_questions'), fn ($query) => $query->whereNotExists(
                fn ($used) => $used->select(DB::raw(1))
                    ->from('report_template_questions')
                    ->whereColumn('report_template_questions.narrative_question_id', 'narrative_questions.id'),
            ))
            ->delete();
    }
};
