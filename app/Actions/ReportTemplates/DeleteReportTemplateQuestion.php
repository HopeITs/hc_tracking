<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use App\Notifications\ActivityRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Delete a narrative question of one report template that no monthly report
 * has answered (contracts.md §12.4, Y-07). An answered question is switched
 * off instead (SetReportTemplateQuestionActive). The bank is never written.
 * An answer is a written one, or any row of a report already sent
 * (answersThatCount()); the empty rows a draft saved for the question go
 * with it, so a report sent later never shows a deleted question.
 *
 * Records `report_template.question_removed` on the template, activity only,
 * with the question id.
 */
final class DeleteReportTemplateQuestion
{
    public function __construct(private ActivityRecorder $activities) {}

    /**
     * @throws ModelNotFoundException<ReportTemplateQuestion> when the question is not on this template
     * @throws ValidationException when a monthly report answer points at the question
     */
    public function handle(ReportTemplate $template, int $questionId): void
    {
        DB::transaction(function () use ($template, $questionId): void {
            Gate::authorize('manage', $template);

            $question = $template->questions()->whereKey($questionId)->lockForUpdate()->firstOrFail();

            if (self::answersThatCount()->where('report_template_question_id', $question->id)->exists()) {
                throw ValidationException::withMessages(['question' => __('report_templates.question_has_answers')]);
            }

            self::clearEmptyDraftAnswers($question);
            $question->delete();

            $this->activities->record($template, 'report_template.question_removed', properties: ['question_id' => $question->id], notify: false);
        });
    }

    /**
     * The answers that tie a question to the reports: a written one, or any
     * row of a report no longer in draft (a sent report shows what it was
     * asked). An empty row a draft saved is not an answer.
     *
     * @return Builder<MonthlyReportAnswer>
     */
    public static function answersThatCount(): Builder
    {
        return MonthlyReportAnswer::query()->where(fn (Builder $query) => $query
            ->whereNotNull('monthly_report_answers.answer')
            ->orWhereIn('monthly_report_answers.monthly_report_id', MonthlyReport::query()->where('status', '!=', MonthlyReportStatus::Draft->value)->select('id')));
    }

    /**
     * Delete the empty rows drafts saved for the question, before it is
     * deleted or asked at another time.
     */
    public static function clearEmptyDraftAnswers(ReportTemplateQuestion $question): void
    {
        MonthlyReportAnswer::query()
            ->where('report_template_question_id', $question->id)
            ->whereNull('answer')
            ->whereIn('monthly_report_id', MonthlyReport::query()->where('status', MonthlyReportStatus::Draft->value)->select('id'))
            ->delete();
    }
}
