<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\MonthlyReportStatus;
use App\Enums\QuestionResponder;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\Proposal;
use App\Models\ReportTemplateQuestion;
use App\Support\MonthlyReportGuard;
use App\Support\Reporting\QuarterEnds;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Save the narrative answers of a report (contracts §13, §13.1 item 3,
 * D-43a). Each answer names an active question of the report's template
 * asked in the report's month, and for a quarter-end question the proposal
 * whose quarter ends that month (Q14); one other pair rejects the whole
 * batch. The question's text is copied at answer time. Answers are optional
 * on submit.
 *
 * The preparer writes the center's questions while the report is a draft;
 * the validator writes the MEAL questions while it is submitted. Either side
 * touching the other's question → 403.
 */
final class SaveMonthlyReportAnswers
{
    /**
     * @param  list<array{question_id: int, proposal_id?: int|null, answer: ?string}>  $answers
     */
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus, array $answers): MonthlyReport
    {
        return DB::transaction(function () use ($report, $expectedStatus, $answers): MonthlyReport {
            $byValidator = $expectedStatus === MonthlyReportStatus::Submitted;
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, $byValidator ? 'fillMealLines' : 'update');

            Validator::make(['answers' => $answers], [
                'answers' => ['array', 'list'],
                'answers.*.question_id' => ['required', 'integer'],
                'answers.*.proposal_id' => ['nullable', 'integer'],
                'answers.*.answer' => ['nullable', 'string', 'max:5000'],
            ], [
                'answers.*.answer.max' => __('monthly_reports.answer_too_long', ['max' => 5000]),
            ])->validate();

            $keys = array_map(fn (array $answer): string => self::slotKey((int) $answer['question_id'], isset($answer['proposal_id']) ? (int) $answer['proposal_id'] : null), $answers);

            if (count(array_unique($keys)) !== count($keys)) {
                throw ValidationException::withMessages(['answers.0.question_id' => __('validation.distinct', ['attribute' => 'question id'])]);
            }

            $slots = self::slots($locked)->keyBy('key');
            $missing = array_values(array_diff($keys, $slots->keys()->all()));

            if ($missing !== []) {
                throw (new ModelNotFoundException)->setModel(ReportTemplateQuestion::class, $missing);
            }

            $responder = $byValidator ? QuestionResponder::Meal : QuestionResponder::Center;

            foreach ($keys as $key) {
                if ($slots->get($key)['question']->answered_by !== $responder) {
                    throw new AuthorizationException;
                }
            }

            foreach ($answers as $index => $answer) {
                $slot = $slots->get($keys[$index]);
                $text = trim((string) ($answer['answer'] ?? ''));

                MonthlyReportAnswer::query()->updateOrCreate(
                    [
                        'monthly_report_id' => $locked->id,
                        'report_template_question_id' => $slot['question']->id,
                        'proposal_id' => $slot['proposal']?->id,
                    ],
                    ['question_text' => $slot['question']->text_ar, 'answer' => $text === '' ? null : $text],
                );
            }

            return $locked;
        });
    }

    /**
     * The questions the report asks: active questions of its
     * template asked in its month, in MEAL's order. A quarter-end question
     * is asked only when some proposal of the template ends its quarter in
     * the month; `$aProposalEndsItsQuarter` spares the lookup when known.
     *
     * @return Builder<ReportTemplateQuestion>
     */
    public static function questions(MonthlyReport $report, ?bool $aProposalEndsItsQuarter = null): Builder
    {
        $aProposalEndsItsQuarter ??= QuarterEnds::proposalsEndingIn($report->template, self::monthOf($report))->isNotEmpty();

        return ReportTemplateQuestion::query()
            ->where('report_template_id', $report->report_template_id)
            ->active()
            ->askedIn($aProposalEndsItsQuarter)
            ->ordered();
    }

    /**
     * What the report answers this month, in MEAL's order: a monthly
     * question once (no proposal), a quarter-end question once per proposal
     * whose quarter ends in the month. `key` is slotKey().
     *
     * @return Collection<int, array{key: string, question: ReportTemplateQuestion, proposal: Proposal|null}>
     */
    public static function slots(MonthlyReport $report): Collection
    {
        $month = self::monthOf($report);
        $ending = QuarterEnds::proposalsEndingIn($report->template, $month);
        $slots = new Collection;

        foreach (self::questions($report, $ending->isNotEmpty())->get() as $question) {
            $question->setRelation('template', $report->template);

            foreach ($question->askedFor($month, $ending) as $proposal) {
                $slots->push(['key' => self::slotKey($question->id, $proposal?->id), 'question' => $question, 'proposal' => $proposal]);
            }
        }

        return $slots;
    }

    /**
     * The MEAL slots of the month whose answer is still empty: what
     * validating waits for.
     *
     * @return Collection<int, array{key: string, question: ReportTemplateQuestion, proposal: Proposal|null}>
     */
    public static function unansweredMealSlots(MonthlyReport $report): Collection
    {
        $written = $report->answers()->get(['report_template_question_id', 'proposal_id', 'answer'])
            ->filter(fn (MonthlyReportAnswer $answer): bool => filled($answer->answer))
            ->map(fn (MonthlyReportAnswer $answer): string => self::slotKey((int) $answer->report_template_question_id, $answer->proposal_id))
            ->all();

        return self::slots($report)
            ->filter(fn (array $slot): bool => $slot['question']->answered_by === QuestionResponder::Meal && ! in_array($slot['key'], $written, true))
            ->values();
    }

    /**
     * The key of one answer slot: the question id, with `-{proposal id}`
     * for a quarter-end answer. Also the page's `answers.{key}` input.
     */
    public static function slotKey(int $questionId, ?int $proposalId): string
    {
        return $proposalId === null ? (string) $questionId : $questionId.'-'.$proposalId;
    }

    /**
     * The question and proposal ids a slotKey() names.
     *
     * @return array{0: int, 1: int|null}
     */
    public static function parseSlotKey(string $key): array
    {
        [$questionId, $proposalId] = array_pad(explode('-', $key, 2), 2, null);

        return [(int) $questionId, $proposalId === null ? null : (int) $proposalId];
    }

    private static function monthOf(MonthlyReport $report): CarbonImmutable
    {
        return CarbonImmutable::parse($report->period)->startOfMonth();
    }
}
