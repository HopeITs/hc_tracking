<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The two starting bank questions that asked about "the project", old
     * text => new text, per language (DefaultNarrativeQuestions).
     *
     * @var array<string, array<string, string>>
     */
    private const array Rewordings = [
        'text_en' => [
            'What were the project\'s main achievements this month?' => 'What were the center\'s main achievements this month?',
            'What progress did the project make towards its results this quarter, and what lessons were learned?' => 'What progress did the center make towards its results this quarter, and what lessons were learned?',
        ],
        'text_ar' => [
            'ما أبرز الإنجازات التي حققها المشروع هذا الشهر؟' => 'ما أبرز الإنجازات التي حققها المركز هذا الشهر؟',
            'ما مدى التقدم نحو نتائج المشروع خلال هذا الربع، وما الدروس المستفادة؟' => 'ما مدى التقدم نحو نتائج المركز خلال هذا الربع، وما الدروس المستفادة؟',
        ],
    ];

    /**
     * Project removal cleanup: the bank's default questions ask about "the
     * center". A stored question moves to the new wording only where its
     * text still equals the old default word for word, one language at a
     * time, so nothing MEAL wrote is overwritten. The same goes for the
     * copies report templates took of those questions
     * (`report_template_questions`); a monthly report's answers keep the
     * question as it was asked.
     *
     * Self-contained (no application class) and safe to re-run. `down()`
     * puts the old wording back on the rows that still carry the new one.
     */
    public function up(): void
    {
        $this->reword(forward: true);
    }

    public function down(): void
    {
        $this->reword(forward: false);
    }

    private function reword(bool $forward): void
    {
        foreach (['narrative_questions', 'report_template_questions'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (self::Rewordings as $column => $texts) {
                foreach ($forward ? $texts : array_flip($texts) as $from => $to) {
                    DB::table($table)->where($column, $from)->update([$column => $to, 'updated_at' => now()]);
                }
            }
        }
    }
};
