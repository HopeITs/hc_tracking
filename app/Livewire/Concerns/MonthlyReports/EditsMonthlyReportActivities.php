<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\MonthlyReports;

use App\Actions\MonthlyReports\SaveMonthlyReportActivities;
use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Activities this month and the narrative answers of monthly-reports/show
 * (T17B slice 2; contracts §13, §13.1 item 3, D-43a, D-51). A status change
 * or a blur sends that one activity row, whole, to
 * SaveMonthlyReportActivities; a blur on an answer sends that answer to
 * SaveMonthlyReportAnswers. Both with the status the page rendered; errors
 * come back onto the field, and a row the server refuses stays in the form.
 *
 * Requires ReadsMonthlyReport.
 *
 * @property-read MonthlyReport $report  #[Computed] report()
 * @property-read list<array<string, mixed>> $activities  #[Computed] activities()
 */
trait EditsMonthlyReportActivities
{
    /**
     * The entered activity rows, keyed by activity (result) id:
     * {status, reason, started_on, completed_on, executed_on, note}.
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $activityEntries = [];

    /**
     * The entered answers, keyed by template question id.
     *
     * @var array<int|string, string>
     */
    public array $answers = [];

    /**
     * Save the activity row whose field just changed. Livewire sends the
     * whole array (no key) when several fields changed in one request, so
     * then every row is saved; a row left entirely blank that has no saved
     * entry is skipped (saveActivityEntry), so no empty entry appears.
     */
    public function updatedActivityEntries(mixed $value, ?string $key = null): void
    {
        $resultIds = $key === null ? array_keys($this->activityEntries) : [explode('.', $key)[0]];

        foreach ($resultIds as $resultId) {
            $this->saveActivityEntry((int) $resultId);
        }
    }

    protected function saveActivityEntry(int $resultId): void
    {
        $this->forgetErrorsUnder('activityEntries.'.$resultId);
        $state = $this->activityEntries[$resultId] ?? [];

        $entry = ['result_id' => $resultId];

        foreach (['status', 'reason', 'started_on', 'completed_on', 'executed_on', 'note'] as $field) {
            $entry[$field] = self::filledText($state[$field] ?? null);
        }

        $blank = array_filter($entry, fn (mixed $value, string $field): bool => $field !== 'result_id' && $value !== null, ARRAY_FILTER_USE_BOTH) === [];

        if ($blank && $this->report->activityEntries->firstWhere('result_id', $resultId) === null) {
            return;
        }

        try {
            app(SaveMonthlyReportActivities::class)->handle($this->report, $this->renderedStatus(), [$entry]);
        } catch (ValidationException $exception) {
            $this->showNarrativeErrors($exception->errors(), 'entries.0.', 'activityEntries.'.$resultId);

            return;
        } catch (AuthorizationException) {
            $this->refuseNarrativeSave();

            return;
        } catch (ModelNotFoundException) {
            $this->addError('activityEntries.'.$resultId, __('monthly_reports.activity_not_in_report'));

            return;
        }

        $this->forgetMonthlyReport();
    }

    /**
     * Save the answer that was just left. Livewire sends the whole array
     * (no key) when several answers changed in one request, so then every
     * answer is saved.
     */
    public function updatedAnswers(mixed $value, ?string $key = null): void
    {
        $slotKeys = $key === null ? array_keys($this->answers) : [explode('.', $key)[0]];

        foreach ($slotKeys as $slotKey) {
            $this->saveAnswer((string) $slotKey);
        }
    }

    /**
     * Save one answer by its slot key: the question id, with `-{proposal id}`
     * for a quarter-end question (SaveMonthlyReportAnswers::slotKey()).
     */
    protected function saveAnswer(string $slotKey): void
    {
        $this->forgetErrorsUnder('answers.'.$slotKey);
        [$questionId, $proposalId] = SaveMonthlyReportAnswers::parseSlotKey($slotKey);

        try {
            app(SaveMonthlyReportAnswers::class)->handle($this->report, $this->renderedStatus(), [
                ['question_id' => $questionId, 'proposal_id' => $proposalId, 'answer' => self::filledText($this->answers[$slotKey] ?? null)],
            ]);
        } catch (ValidationException $exception) {
            $this->showNarrativeErrors($exception->errors(), 'answers.0.answer', 'answers.'.$slotKey);

            return;
        } catch (AuthorizationException) {
            $this->refuseNarrativeSave();

            return;
        } catch (ModelNotFoundException) {
            unset($this->answers[$slotKey]);

            return;
        }

        $this->forgetMonthlyReport();
    }

    /**
     * Fill the activity rows and answers from what is stored.
     */
    protected function seedNarrative(): void
    {
        $this->activityEntries = [];

        foreach ($this->activities as $activity) {
            $this->activityEntries[$activity['id']] = [
                'status' => $activity['status']->value ?? '',
                'reason' => $activity['reason'] ?? '',
                'started_on' => $activity['started_on'] ?? '',
                'completed_on' => $activity['completed_on'] ?? '',
                'executed_on' => $activity['executed_on'] ?? '',
                'note' => $activity['note'] ?? '',
            ];
        }

        $this->answers = [];

        foreach ($this->narrativeBlocks as $block) {
            if ($block['editable']) {
                $this->answers[$block['key']] = $block['answer'] ?? '';
            }
        }
    }

    /**
     * Put `{prefix}{field}` errors on `{target}.{field}`; anything about the
     * report itself (stale) is a toast and a reload.
     *
     * @param  array<string, list<string>>  $errors
     */
    protected function showNarrativeErrors(array $errors, string $prefix, string $target): void
    {
        foreach ($errors as $key => $messages) {
            if (! str_starts_with($key, $prefix)) {
                Flux::toast(variant: 'danger', text: $messages[0]);
                $this->forgetMonthlyReport();
                $this->seedNarrative();

                return;
            }

            $field = ltrim(substr($key, strlen($prefix)), '.');
            $this->addError($field === '' ? $target : $target.'.'.$field, $messages[0]);
        }
    }

    /**
     * A save the policy refused: the report was submitted or the
     * permission is gone.
     */
    protected function refuseNarrativeSave(): void
    {
        $this->refuseSave();
        $this->seedNarrative();
    }

    /**
     * Say why a save was refused and reload the report, leaving every input
     * as typed: the caller puts back only the inputs of what it saved.
     */
    protected function refuseSave(): void
    {
        $locked = $this->report->status !== MonthlyReportStatus::Draft;
        Flux::toast(variant: 'danger', text: $locked ? __('monthly_reports.locked') : __('monthly_reports.not_allowed'));
        $this->forgetMonthlyReport();
    }

    protected function forgetErrorsUnder(string $path): void
    {
        $bag = $this->getErrorBag();

        foreach ($bag->keys() as $key) {
            if ($key === $path || str_starts_with($key, $path.'.')) {
                $bag->forget($key);
            }
        }
    }

    protected static function filledText(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}
