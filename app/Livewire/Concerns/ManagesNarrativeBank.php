<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Actions\NarrativeQuestions\DeactivateNarrativeQuestion;
use App\Actions\NarrativeQuestions\DeleteNarrativeQuestion;
use App\Actions\NarrativeQuestions\MoveNarrativeQuestion;
use App\Actions\NarrativeQuestions\ReactivateNarrativeQuestion;
use App\Actions\NarrativeQuestions\SaveNarrativeQuestion;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\NarrativeQuestion;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The org-wide narrative question bank (contracts.md 12.4, D-43) as a page
 * section: the search, the three buttons, the ordered lists and the dialogs
 * of resources/views/pages/admin/_narrative-questions-*. Used by the old bank
 * page and by the Question bank tab of the Library. Every write goes through
 * an App\Actions\NarrativeQuestions action, which authorizes again under
 * lock; a host with a stricter rule overrides authorizeBankEditing().
 *
 * @property-read Collection<int, NarrativeQuestion> $questions  #[Computed] questions()
 * @property-read Collection<int, NarrativeQuestion> $searchedQuestions  #[Computed] searchedQuestions()
 * @property-read array{monthly: int, quarter_end: int, off: int, total: int} $focusCounts  #[Computed] focusCounts()
 * @property-read array<string, array{frequency: NarrativeQuestionFrequency, questions: Collection<int, NarrativeQuestion>}> $groups  #[Computed] groups()
 */
trait ManagesNarrativeBank
{
    #[Url(except: '')]
    public string $search = '';

    /** monthly | quarter_end | off: the three plain answers at the top of the page. */
    #[Url(except: '')]
    public string $focus = '';

    public bool $showQuestionModal = false;

    public ?int $editingQuestionId = null;

    public string $textAr = '';

    public string $textEn = '';

    public string $questionFrequency = '';

    public bool $showDeactivateModal = false;

    public ?int $deactivatingQuestionId = null;

    public string $deactivatingQuestionName = '';

    public bool $showDeleteModal = false;

    public ?int $deletingQuestionId = null;

    public string $deletingQuestionName = '';

    /** A used question cannot be deleted: the delete dialog offers to switch it off instead. */
    public bool $deletingQuestionInUse = false;

    /** Read out by the polite live region after a move, so a keyboard user hears the new position. */
    public string $announcement = '';

    /**
     * A host narrows who may edit the bank here (the Library: the MEAL Manager).
     */
    protected function authorizeBankEditing(): void {}

    /**
     * The whole bank in one query; the search, the buttons and the groups are
     * applied in memory (a bank holds a handful of questions).
     *
     * @return Collection<int, NarrativeQuestion>
     */
    #[Computed]
    public function questions(): Collection
    {
        return NarrativeQuestion::query()->ordered()->get();
    }

    /**
     * The questions matching the search, each tagged with one status word:
     * `off` (switched off) or the frequency it is asked at.
     *
     * @return Collection<int, NarrativeQuestion>
     */
    #[Computed]
    public function searchedQuestions(): Collection
    {
        $term = mb_strtolower(trim($this->search));

        return $this->questions
            ->each(fn (NarrativeQuestion $question) => $question->setAttribute('status', $question->is_active ? $question->frequency->value : 'off'))
            ->when($term !== '', fn (Collection $questions) => $questions->filter(fn (NarrativeQuestion $question): bool => str_contains(mb_strtolower($question->text_ar.' '.$question->text_en), $term)));
    }

    /**
     * How many questions sit under each button: disjoint, added up to the
     * total, and read under the search, so a click shows exactly that many.
     *
     * @return array{monthly: int, quarter_end: int, off: int, total: int}
     */
    #[Computed]
    public function focusCounts(): array
    {
        $byStatus = $this->searchedQuestions->countBy('status');

        return [
            'monthly' => (int) $byStatus->get('monthly', 0),
            'quarter_end' => (int) $byStatus->get('quarter_end', 0),
            'off' => (int) $byStatus->get('off', 0),
            'total' => $this->searchedQuestions->count(),
        ];
    }

    /**
     * The frequencies shown, each with its questions in order.
     *
     * @return array<string, array{frequency: NarrativeQuestionFrequency, questions: Collection<int, NarrativeQuestion>}>
     */
    #[Computed]
    public function groups(): array
    {
        $visible = $this->focus === '' ? $this->searchedQuestions : $this->searchedQuestions->where('status', $this->focus);
        $groups = [];

        foreach (NarrativeQuestionFrequency::cases() as $case) {
            $groups[$case->value] = [
                'frequency' => $case,
                'questions' => $visible->filter(fn (NarrativeQuestion $question): bool => $question->frequency === $case)->values(),
            ];
        }

        return $groups;
    }

    public function setFocus(string $focus): void
    {
        $this->focus = $this->focus === $focus || ! in_array($focus, ['monthly', 'quarter_end', 'off'], true) ? '' : $focus;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->focus = '';
    }

    public function openCreateModal(): void
    {
        $this->authorizeBankEditing();

        Gate::authorize('create', NarrativeQuestion::class);

        $this->resetQuestionForm();
        $this->questionFrequency = (NarrativeQuestionFrequency::tryFrom($this->focus) ?? NarrativeQuestionFrequency::Monthly)->value;
        $this->showQuestionModal = true;
    }

    public function openEditModal(int $questionId): void
    {
        $this->authorizeBankEditing();

        $question = NarrativeQuestion::query()->findOrFail($questionId);

        Gate::authorize('update', $question);

        $this->resetQuestionForm();
        $this->editingQuestionId = $question->id;
        $this->textAr = $question->text_ar;
        $this->textEn = (string) $question->text_en;
        $this->questionFrequency = $question->frequency->value;
        $this->showQuestionModal = true;
    }

    public function saveQuestion(): void
    {
        $this->authorizeBankEditing();

        try {
            app(SaveNarrativeQuestion::class)->handle($this->editingQuestionId, [
                'text_ar' => $this->textAr,
                'text_en' => $this->textEn,
                'frequency' => $this->questionFrequency,
            ]);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [match ($key) {
                    'text_en' => 'textEn',
                    'frequency' => 'questionFrequency',
                    default => 'textAr',
                } => $messages])->all(),
            );
        }

        $isCreate = $this->editingQuestionId === null;

        $this->closeQuestionModal();
        $this->forgetLists();

        Flux::toast(variant: 'success', text: __($isCreate ? 'narrative_questions.created' : 'narrative_questions.updated'));
    }

    public function closeQuestionModal(): void
    {
        $this->showQuestionModal = false;
        $this->resetQuestionForm();
    }

    public function confirmDeactivate(int $questionId): void
    {
        $this->authorizeBankEditing();

        $question = NarrativeQuestion::query()->findOrFail($questionId);

        Gate::authorize('update', $question);

        $this->deactivatingQuestionName = Str::limit($question->localizedText(), 80);
        $this->deactivatingQuestionId = $questionId;
        $this->showDeactivateModal = true;
    }

    public function deactivateQuestion(): void
    {
        $this->authorizeBankEditing();

        if ($this->deactivatingQuestionId === null) {
            return;
        }

        $questionId = $this->deactivatingQuestionId;
        $this->cancelDeactivate();

        $this->runQuestionAction(fn (): mixed => app(DeactivateNarrativeQuestion::class)->handle($questionId), 'narrative_questions.deactivated');
    }

    public function cancelDeactivate(): void
    {
        $this->showDeactivateModal = false;
        $this->deactivatingQuestionId = null;
        $this->deactivatingQuestionName = '';
    }

    /**
     * Turning a question back on loses nothing, so it needs no confirmation.
     */
    public function reactivateQuestion(int $questionId): void
    {
        $this->authorizeBankEditing();

        $this->runQuestionAction(fn (): mixed => app(ReactivateNarrativeQuestion::class)->handle($questionId), 'narrative_questions.reactivated');
    }

    public function confirmDelete(int $questionId): void
    {
        $this->authorizeBankEditing();

        $question = NarrativeQuestion::query()->findOrFail($questionId);

        Gate::authorize('delete', $question);

        $this->deletingQuestionId = $question->id;
        $this->deletingQuestionName = Str::limit($question->localizedText(), 80);
        $this->deletingQuestionInUse = $question->isInUse();
        $this->showDeleteModal = true;
    }

    public function deleteQuestion(): void
    {
        $this->authorizeBankEditing();

        if ($this->deletingQuestionId === null) {
            return;
        }

        $questionId = $this->deletingQuestionId;
        $this->cancelDelete();

        $this->runQuestionAction(function () use ($questionId): void {
            app(DeleteNarrativeQuestion::class)->handle($questionId);
        }, 'narrative_questions.deleted');
    }

    /**
     * The delete dialog of a used question: switch it off, as the message explains.
     */
    public function deactivateInsteadOfDelete(): void
    {
        $this->authorizeBankEditing();

        if ($this->deletingQuestionId === null) {
            return;
        }

        $questionId = $this->deletingQuestionId;
        $this->cancelDelete();

        $this->runQuestionAction(fn (): mixed => app(DeactivateNarrativeQuestion::class)->handle($questionId), 'narrative_questions.deactivated');
    }

    public function cancelDelete(): void
    {
        $this->showDeleteModal = false;
        $this->deletingQuestionId = null;
        $this->deletingQuestionName = '';
        $this->deletingQuestionInUse = false;
    }

    /**
     * @param  'up'|'down'  $direction
     */
    public function moveQuestion(int $questionId, string $direction): void
    {
        $this->authorizeBankEditing();

        try {
            $position = app(MoveNarrativeQuestion::class)->handle($questionId, towardsStart: $direction === 'up');
        } catch (ValidationException $exception) {
            $this->forgetLists();

            Flux::toast(variant: 'danger', text: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->forgetLists();

        $question = $this->questions->firstWhere('id', $questionId);

        $this->announcement = $question === null ? '' : __('narrative_questions.moved_to', [
            'text' => Str::limit($question->localizedText(), 80),
            'position' => $position,
            'total' => $this->questions->where('frequency', $question->frequency)->count(),
            'frequency' => $question->frequency->label(),
        ]);

        // Flux disables the clicked button while the request runs, which
        // drops keyboard focus; the list puts it back on the moved row.
        $this->dispatch('narrative-question-moved', questionId: $questionId, direction: $direction === 'up' ? 'up' : 'down');
    }

    /**
     * Run a switch off, switch on or delete; a refusal (in use, stale)
     * becomes a toast rather than a field error, since there is no form.
     *
     * @param  callable(): mixed  $action
     */
    private function runQuestionAction(callable $action, string $successKey): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $this->forgetLists();

            Flux::toast(variant: 'danger', text: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->forgetLists();

        Flux::toast(variant: 'success', text: __($successKey));
    }

    private function forgetLists(): void
    {
        unset($this->questions, $this->searchedQuestions, $this->focusCounts, $this->groups);
    }

    private function resetQuestionForm(): void
    {
        $this->resetValidation();
        $this->editingQuestionId = null;
        $this->textAr = '';
        $this->textEn = '';
        $this->questionFrequency = '';
    }
}
