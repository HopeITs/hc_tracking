<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use App\Notifications\ActivityRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * MEAL adds or edits a narrative question of one report template
 * (contracts.md §12.4, Y-07, D-78). A new question is the template's own
 * (`narrative_question_id` null), active and last in its frequency. An edit
 * changes the two texts and, while the question has no answers, its
 * frequency (it then goes last there). The bank (`narrative_questions`) is
 * never written. The change applies to reports still in `draft`: an answer a
 * draft already holds takes the new Arabic text as its `question_text`;
 * submitted and validated answers keep the text stored when they were sent
 * (D-41).
 *
 * Records `report_template.question_added` / `.question_changed` on the
 * template, activity only (no notification), with the question id.
 */
final class SaveReportTemplateQuestion
{
    public function __construct(private ActivityRecorder $activities) {}

    /**
     * @param  array{text_ar: string, text_en?: ?string, frequency: string}  $data
     * @param  string|null  $expectedUpdatedAt  the question's versionOf() as the editor read it (the page sends it), or its `updated_at`; any other value is stale
     *
     * @throws ModelNotFoundException<ReportTemplateQuestion> when the question is not on this template
     * @throws ValidationException
     */
    public function handle(ReportTemplate $template, ?int $questionId, array $data, ?string $expectedUpdatedAt = null): ReportTemplateQuestion
    {
        return DB::transaction(function () use ($template, $questionId, $data, $expectedUpdatedAt): ReportTemplateQuestion {
            Gate::authorize('manage', $template);

            $question = $questionId === null
                ? new ReportTemplateQuestion
                : $template->questions()->whereKey($questionId)->lockForUpdate()->firstOrFail();

            if ($question->exists && $expectedUpdatedAt !== null && ! $this->isCurrent($question, $expectedUpdatedAt)) {
                throw ValidationException::withMessages(['question' => __('report_templates.stale')]);
            }

            $validated = $this->validate($data);
            $frequencyChanged = ! $question->exists || $question->frequency->value !== $validated['frequency'];

            if ($question->exists && $frequencyChanged && $this->hasAnswers($question)) {
                throw ValidationException::withMessages(['frequency' => __('report_templates.question_frequency_locked')]);
            }

            $question->fill($validated);

            if ($frequencyChanged) {
                $question->forceFill(['sort_order' => $this->nextPosition($template, $validated['frequency'])]);

                if ($question->exists) {
                    DeleteReportTemplateQuestion::clearEmptyDraftAnswers($question);
                }
            }

            if (! $question->exists) {
                $question->forceFill(['report_template_id' => $template->id, 'narrative_question_id' => null]);
                $question->save();

                $this->activities->record($template, 'report_template.question_added', properties: ['question_id' => $question->id], notify: false);

                return $question;
            }

            if ($question->isDirty()) {
                $reworded = $question->isDirty('text_ar');
                $question->save();

                if ($reworded) {
                    $this->rewordDraftAnswers($question);
                }

                $this->activities->record($template, 'report_template.question_changed', properties: ['question_id' => $question->id], notify: false);
            }

            return $question;
        });
    }

    /**
     * The changed flag of a save: whether handle() created the question or
     * wrote any of its columns. A save that changed nothing must notify nobody.
     */
    public static function changed(ReportTemplateQuestion $question): bool
    {
        return $question->wasRecentlyCreated || $question->wasChanged();
    }

    /**
     * Answers of reports still in draft carry the question's text as it will
     * be sent: follow the new wording.
     */
    private function rewordDraftAnswers(ReportTemplateQuestion $question): void
    {
        MonthlyReportAnswer::query()
            ->where('report_template_question_id', $question->id)
            ->whereIn('monthly_report_id', MonthlyReport::query()->where('status', MonthlyReportStatus::Draft->value)->select('id'))
            ->update(['question_text' => $question->text_ar]);
    }

    /**
     * The question as the dialog edits it, with its `updated_at`: what the
     * page sends back so an edit made meanwhile is stale even within the same
     * second (`updated_at` keeps whole seconds only).
     */
    public static function versionOf(ReportTemplateQuestion $question): string
    {
        return sha1((string) json_encode([
            $question->updated_at?->format('Y-m-d H:i:s'),
            $question->text_ar,
            $question->text_en,
            $question->frequency->value,
        ]));
    }

    /**
     * Whether the question is still as the editor read it: its versionOf(),
     * or its `updated_at` to the second.
     */
    private function isCurrent(ReportTemplateQuestion $question, string $expectedUpdatedAt): bool
    {
        if (hash_equals(self::versionOf($question), $expectedUpdatedAt)) {
            return true;
        }

        if ($question->updated_at === null || preg_match('/^[0-9a-f]{40}$/', $expectedUpdatedAt) === 1) {
            return false;
        }

        try {
            return CarbonImmutable::parse($expectedUpdatedAt)->equalTo($question->updated_at);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Changing when an answered question is asked would orphan its answers
     * (DeleteReportTemplateQuestion::answersThatCount(): an empty draft row
     * is not one, and is cleared when the frequency changes).
     */
    private function hasAnswers(ReportTemplateQuestion $question): bool
    {
        return DeleteReportTemplateQuestion::answersThatCount()->where('report_template_question_id', $question->id)->exists();
    }

    /**
     * The position after the last question of the frequency on this
     * template, with that frequency's rows locked in ascending id order.
     */
    private function nextPosition(ReportTemplate $template, string $frequency): int
    {
        $positions = $template->questions()
            ->where('frequency', $frequency)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('sort_order');

        return (int) $positions->max() + 1;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{text_ar: string, text_en: ?string, frequency: string}
     */
    private function validate(array $input): array
    {
        $trimmed = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        /** @var array{text_ar: string, text_en: ?string, frequency: string} */
        return Validator::make(
            [
                'text_ar' => $trimmed($input['text_ar'] ?? null),
                'text_en' => $trimmed($input['text_en'] ?? null),
                'frequency' => $trimmed($input['frequency'] ?? null),
            ],
            [
                'text_ar' => ['required', 'string', 'max:1000'],
                'text_en' => ['nullable', 'string', 'max:1000'],
                'frequency' => ['required', 'string', Rule::in(NarrativeQuestionFrequency::values())],
            ],
            [
                'text_ar.required' => __('narrative_questions.enter_arabic_text'),
                'text_ar.max' => __('narrative_questions.arabic_text_too_long'),
                'text_en.max' => __('narrative_questions.english_text_too_long'),
                'frequency.required' => __('narrative_questions.choose_frequency'),
                'frequency.in' => __('narrative_questions.choose_frequency'),
            ],
        )->validate();
    }
}
