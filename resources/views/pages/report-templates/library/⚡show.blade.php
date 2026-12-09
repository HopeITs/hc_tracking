<?php

use App\Actions\ProgramTemplates\ApplyProgramTemplate;
use App\Actions\ProgramTemplates\DeleteProgramTemplate;
use App\Actions\ProgramTemplates\DuplicateProgramTemplate;
use App\Actions\ProgramTemplates\RemoveProgramTemplateField;
use App\Actions\ProgramTemplates\SaveProgramTemplate;
use App\Actions\ProgramTemplates\SaveProgramTemplateBeneficiaries;
use App\Actions\ProgramTemplates\SaveProgramTemplateField;
use App\Actions\ProgramTemplates\SaveProgramTemplateFileTypes;
use App\Actions\ProgramTemplates\UpdateProgramTemplateChoices;
use App\Enums\ExtraFieldType;
use App\Enums\IndicatorCollector;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\EvidenceType;
use App\Models\LibraryIndicator;
use App\Models\NarrativeQuestion;
use App\Models\ProgramTemplate;
use App\Support\Reporting\BeneficiaryLayout;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| One template of the report templates library (Report Template Builder, Task
| 1.8). It opens as a read-only preview of the monthly report it gives the
| center: indicators, beneficiaries table, questions (a normal or quarter-end
| month), extra fields and supporting files. The MEAL Manager turns on Edit on
| the same page to tick indicators and questions and change the settings; the
| others only read. Every tick is saved at once and marks the template
| "unapplied"; a sticky bar then asks whether the change reaches new report
| templates only or the running ones too. Duplicate and Delete each confirm
| first; Delete is refused while a report template uses it or for the last
| template of its program.
*/
new #[Layout('layouts::desk'), Title('titles.program_template')] class extends Component
{
    #[Locked]
    public int $programTemplateId;

    public string $name = '';

    /** The editor is on (MEAL Manager only); otherwise the page is the preview. */
    #[Url(except: false)]
    public bool $editing = false;

    /** Which month the preview shows: normal | quarter. */
    public string $previewMonth = 'normal';

    /** The editor's search over the indicator library. */
    public string $indicatorSearch = '';

    public bool $showDuplicateModal = false;

    public bool $showDeleteModal = false;

    /** The age groups as typed, comma separated. */
    public string $ageGroups = '';

    /** The extra field being added: labels, type, when asked, required, choices (one per line). */
    public string $fieldLabelEn = '';

    public string $fieldLabelAr = '';

    public string $fieldType = 'short_text';

    public string $fieldFrequency = 'monthly';

    public bool $fieldRequired = false;

    public string $fieldChoices = '';

    /**
     * Bumped when a tick is refused. The checkboxes carry it in their
     * wire:key, so they are rendered anew: morphing keeps the `checked`
     * attribute, which never changed, and would leave the refused box showing
     * the click instead of what was saved.
     */
    public int $checkboxRevision = 0;

    public function mount(ProgramTemplate $programTemplate): void
    {
        Gate::authorize('view', $programTemplate);

        $this->programTemplateId = $programTemplate->id;
        $this->name = $programTemplate->name;
        $this->ageGroups = implode(', ', BeneficiaryLayout::forTemplate($programTemplate)['age_groups'] ?? $programTemplate->age_groups ?? BeneficiaryLayout::DEFAULT_AGE_GROUPS);
        $this->editing = $this->editing && Gate::allows('manage', $programTemplate);
    }

    #[Computed]
    public function template(): ProgramTemplate
    {
        return ProgramTemplate::query()->with(['program', 'indicators', 'questions', 'fields', 'requiredFileTypes'])->findOrFail($this->programTemplateId);
    }

    #[Computed]
    public function canManage(): bool
    {
        return Gate::allows('manage', $this->template);
    }

    #[Computed]
    public function runningCount(): int
    {
        return $this->template->reportTemplates()->count();
    }

    /**
     * The library indicators of the template's program (and the general ones),
     * plus any already chosen.
     *
     * @return Collection<int, LibraryIndicator>
     */
    #[Computed]
    public function indicatorOptions(): Collection
    {
        $chosen = $this->template->indicators->modelKeys();

        return LibraryIndicator::query()
            ->where(fn ($query) => $query->where('is_active', true)->where(fn ($inner) => $inner->whereNull('program_id')->orWhere('program_id', $this->template->program_id))->orWhereKey($chosen))
            ->orderBy('code')
            ->get();
    }

    /**
     * The active bank questions plus any already chosen, in bank order.
     *
     * @return Collection<int, NarrativeQuestion>
     */
    #[Computed]
    public function questionOptions(): Collection
    {
        $chosen = $this->template->questions->modelKeys();

        return NarrativeQuestion::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhereKey($chosen))
            ->ordered()
            ->get();
    }

    public function saveName(): void
    {
        Gate::authorize('manage', $this->template);

        $this->save(fn () => app(SaveProgramTemplate::class)->handle($this->template, ['name' => $this->name]), 'name');

        Flux::toast(variant: 'success', text: __('program_templates.show.renamed'));
    }

    public function startEditing(): void
    {
        Gate::authorize('manage', $this->template);

        $this->editing = true;
    }

    public function stopEditing(): void
    {
        $this->editing = false;
        $this->indicatorSearch = '';
    }

    public function showPreviewMonth(string $month): void
    {
        $this->previewMonth = $month === 'quarter' ? 'quarter' : 'normal';
    }

    public function openDuplicateModal(): void
    {
        Gate::authorize('manage', $this->template);

        $this->showDuplicateModal = true;
    }

    public function closeDuplicateModal(): void
    {
        $this->showDuplicateModal = false;
    }

    /**
     * Confirm in the Duplicate dialog. Only an open dialog duplicates, so a
     * second click queued behind the first makes no second copy.
     */
    public function duplicate(): void
    {
        Gate::authorize('manage', $this->template);

        if (! $this->showDuplicateModal) {
            return;
        }

        $this->showDuplicateModal = false;
        $copy = app(DuplicateProgramTemplate::class)->handle($this->template);

        Flux::toast(variant: 'success', text: __('program_templates.show.duplicated'));

        $this->redirectRoute('report-templates.library.show', $copy, navigate: true);
    }

    /**
     * Why Delete is refused (a report template uses it, or it is the last of
     * its program), or null when it may go.
     */
    #[Computed]
    public function deleteRefusal(): ?string
    {
        return DeleteProgramTemplate::refusal($this->template);
    }

    /**
     * Ask before deleting; a refused delete says why instead of asking.
     */
    public function openDeleteModal(): void
    {
        Gate::authorize('manage', $this->template);

        if ($this->deleteRefusal !== null) {
            Flux::toast(variant: 'danger', text: $this->deleteRefusal);

            return;
        }

        $this->showDeleteModal = true;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
    }

    public function deleteTemplate(): void
    {
        try {
            app(DeleteProgramTemplate::class)->handle($this->template);
        } catch (ValidationException $exception) {
            $this->showDeleteModal = false;
            unset($this->deleteRefusal);

            Flux::toast(variant: 'danger', text: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        Flux::toast(variant: 'success', text: __('program_templates.show.deleted'));

        $this->redirectRoute('report-templates.library.index', navigate: true);
    }

    /**
     * The chosen questions the previewed month asks, in template order.
     *
     * @return \Illuminate\Support\Collection<int, NarrativeQuestion>
     */
    #[Computed]
    public function previewQuestions(): \Illuminate\Support\Collection
    {
        return $this->template->questions->toBase()
            ->filter(fn (NarrativeQuestion $question): bool => $this->previewMonth === 'quarter' || $question->frequency === NarrativeQuestionFrequency::Monthly)
            ->values();
    }

    /**
     * The library indicators the editor lists, narrowed by its search.
     *
     * @return Collection<int, LibraryIndicator>
     */
    #[Computed]
    public function filteredIndicatorOptions(): Collection
    {
        $needle = mb_strtolower(trim($this->indicatorSearch));

        if ($needle === '') {
            return $this->indicatorOptions;
        }

        return $this->indicatorOptions->filter(fn (LibraryIndicator $indicator): bool => str_contains(mb_strtolower($indicator->code.' '.$indicator->name_en.' '.$indicator->name_ar), $needle))->values();
    }

    public function toggleTracksPeopleReached(): void
    {
        $this->saveBeneficiaries(! $this->template->tracks_people_reached, $this->template->splits_by_age, null);
    }

    public function toggleSplitsByAge(): void
    {
        $splits = ! $this->template->splits_by_age;

        $this->saveBeneficiaries($this->template->tracks_people_reached, $splits, $splits ? $this->ageGroups : null);
    }

    public function saveAgeGroups(): void
    {
        $this->saveBeneficiaries($this->template->tracks_people_reached, $this->template->splits_by_age, $this->ageGroups);
    }

    public function addField(): void
    {
        $this->resetErrorBag('fieldLabelAr');
        $this->resetErrorBag('fieldChoices');

        try {
            app(SaveProgramTemplateField::class)->handle($this->template, null, [
                'label_en' => $this->fieldLabelEn,
                'label_ar' => $this->fieldLabelAr,
                'type' => $this->fieldType,
                'frequency' => $this->fieldFrequency,
                'is_required' => $this->fieldRequired,
                'options' => preg_split('/\R/u', $this->fieldChoices) ?: [],
            ]);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['options'])) {
                $this->addError('fieldChoices', (string) $errors['options'][0]);
            } else {
                $this->addError('fieldLabelAr', (string) collect($errors)->flatten()->first());
            }

            return;
        }

        $this->reset('fieldLabelEn', 'fieldLabelAr', 'fieldType', 'fieldFrequency', 'fieldRequired', 'fieldChoices');
        $this->forget();

        Flux::toast(variant: 'success', text: __('extra_fields.library.added'));
    }

    public function removeField(int $fieldId): void
    {
        app(RemoveProgramTemplateField::class)->handle($this->template, $fieldId);

        $this->forget();

        Flux::toast(variant: 'success', text: __('extra_fields.library.removed'));
    }

    public function toggleIndicator(int $libraryIndicatorId): void
    {
        $indicators = $this->chosenIndicators();

        if (isset($indicators[$libraryIndicatorId])) {
            unset($indicators[$libraryIndicatorId]);
        } else {
            $indicator = LibraryIndicator::query()->findOrFail($libraryIndicatorId);
            $indicators[$libraryIndicatorId] = $indicator->collected_by->value;
        }

        $this->saveChoices($indicators, $this->chosenQuestionIds());
    }

    public function setEnteredBy(int $libraryIndicatorId, string $enteredBy): void
    {
        $indicators = $this->chosenIndicators();

        if (! isset($indicators[$libraryIndicatorId])) {
            return;
        }

        $indicators[$libraryIndicatorId] = $enteredBy;

        $this->saveChoices($indicators, $this->chosenQuestionIds());
    }

    /**
     * The active evidence types plus any already chosen, in their own order.
     *
     * @return Collection<int, EvidenceType>
     */
    #[Computed]
    public function fileTypeOptions(): Collection
    {
        return EvidenceType::query()
            ->where(fn ($query) => $query->active()->orWhereIn('id', $this->template->requiredFileTypes->modelKeys()))
            ->ordered()
            ->get();
    }

    public function toggleFileType(int $evidenceTypeId): void
    {
        Gate::authorize('manage', $this->template);

        $chosen = $this->template->requiredFileTypes->modelKeys();

        $chosen = in_array($evidenceTypeId, $chosen, true)
            ? array_values(array_diff($chosen, [$evidenceTypeId]))
            : [...$chosen, $evidenceTypeId];

        $this->save(fn () => app(SaveProgramTemplateFileTypes::class)->handle($this->template, $chosen), 'file_types');

        $this->forget();
    }

    public function toggleQuestion(int $questionId): void
    {
        $questionIds = $this->chosenQuestionIds();

        $questionIds = in_array($questionId, $questionIds, true)
            ? array_values(array_diff($questionIds, [$questionId]))
            : [...$questionIds, $questionId];

        $this->saveChoices($this->chosenIndicators(), $questionIds);
    }

    /**
     * The sticky bar: carry the changes to new report templates only, or to
     * the running ones too.
     */
    public function apply(bool $toRunning): void
    {
        $touched = app(ApplyProgramTemplate::class)->handle($this->template, $toRunning);

        $this->forget();

        Flux::toast(variant: 'success', text: $toRunning ? trans_choice('program_templates.show.applied_running', $touched) : __('program_templates.show.applied_new_only'));
    }

    /**
     * Save the beneficiaries settings; a refusal lands on the age groups field.
     */
    private function saveBeneficiaries(bool $tracksPeopleReached, bool $splitsByAge, ?string $ageGroups): void
    {
        $this->resetErrorBag('ageGroups');

        try {
            app(SaveProgramTemplateBeneficiaries::class)->handle($this->template, $tracksPeopleReached, $splitsByAge, $ageGroups);
        } catch (ValidationException $exception) {
            $this->addError('ageGroups', (string) collect($exception->errors())->flatten()->first());
            $this->checkboxRevision++;
            $this->forget();

            return;
        }

        $this->forget();
        Flux::toast(variant: 'success', text: __('program_templates.show.beneficiaries_saved'));
    }

    /**
     * @return array<int, string>
     */
    private function chosenIndicators(): array
    {
        return $this->template->indicators->mapWithKeys(fn (LibraryIndicator $indicator): array => [$indicator->id => (string) $indicator->pivot->entered_by])->all();
    }

    /**
     * @return list<int>
     */
    private function chosenQuestionIds(): array
    {
        return $this->template->questions->pluck('id')->map(intval(...))->all();
    }

    /**
     * @param  array<int, string>  $indicators
     * @param  list<int>  $questionIds
     */
    private function saveChoices(array $indicators, array $questionIds): void
    {
        $this->save(fn () => app(UpdateProgramTemplateChoices::class)->handle($this->template, $indicators, $questionIds), 'choices');

        $this->forget();
    }

    /**
     * Run an action; a refusal becomes a toast or a field error.
     */
    private function save(callable $action, string $field): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            if ($field === 'name') {
                throw $exception;
            }

            $this->checkboxRevision++;

            Flux::toast(variant: 'danger', text: (string) collect($exception->errors())->flatten()->first());
        }
    }

    private function forget(): void
    {
        unset($this->template, $this->indicatorOptions, $this->filteredIndicatorOptions, $this->questionOptions, $this->fileTypeOptions, $this->runningCount, $this->previewQuestions, $this->deleteRefusal);
    }
};
?>

@php
    $template = $this->template;
    $canManage = $this->canManage;
    $editing = $editing && $canManage;
@endphp

<div class="flex flex-col gap-5 pb-24" data-program-template-show>
    <x-ui.detail-header
        :back="route('report-templates.library.index')"
        back-in-crumbs
        :breadcrumbs="[['label' => __('titles.library'), 'url' => route('report-templates.library.index')], ['label' => $template->name]]"
        :title="$template->name"
        :subtitle="$template->program->name"
        data-program-template-name
    >
        @if ($canManage && ! $editing)
            <x-slot:actions>
                <x-ui.button tone="primary" icon="pencil-square" wire:click="startEditing" data-test="edit-program-template">{{ __('program_templates.show.edit') }}</x-ui.button>
                <x-ui.button icon="document-duplicate" wire:click="openDuplicateModal" data-test="duplicate-program-template">{{ __('program_templates.show.duplicate') }}</x-ui.button>
                {{-- Shown even when refused: openDeleteModal() then says why (in use, or the last of its program). --}}
                <x-ui.button tone="ghost" icon="trash" wire:click="openDeleteModal" data-test="delete-program-template">{{ __('program_templates.show.delete') }}</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.detail-header>

    <div class="-mt-2 flex flex-wrap gap-2" data-test="program-template-facts">
        @foreach ([
            trans_choice('program_templates.library.indicators_count', $template->indicators->count()),
            trans_choice('program_templates.library.questions_count', $template->questions->count()),
            trans_choice('program_templates.library.fields_count', $template->fields->count()),
            trans_choice('program_templates.library.running_count', $this->runningCount),
        ] as $fact)
            <span class="inline-flex items-center rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-secondary-dark ring-1 ring-panel-border dark:bg-surface-1 dark:text-ink dark:ring-line">{{ $fact }}</span>
        @endforeach
    </div>

    @unless ($canManage)
        <p class="type-meta text-secondary-medium dark:text-ink-muted" data-test="program-template-read-only">{{ __('program_templates.show.read_only') }}</p>
    @endunless

    @if ($editing)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-secondary-soft px-4 py-3 dark:bg-surface-2" data-test="editing-bar">
            <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('program_templates.show.editing_note') }}</p>
            <x-ui.button wire:click="stopEditing" data-test="done-editing">{{ __('program_templates.show.done_editing') }}</x-ui.button>
        </div>

        <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]" data-test="program-template-editor">
            <div class="flex min-w-0 flex-col gap-4">
                @include('pages.report-templates.library._show-edit-choices')
            </div>
            <div class="flex min-w-0 flex-col gap-4">
                @include('pages.report-templates.library._show-edit-settings')
            </div>
        </div>
    @else
        @include('pages.report-templates.library._show-preview')
    @endif

    @include('pages.report-templates.library._show-dialogs')
</div>
