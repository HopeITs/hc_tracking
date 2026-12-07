<?php

use App\Actions\ProgramTemplates\ApplyProgramTemplate;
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
use Livewire\Component;

/*
| One program template of the Library (Report Template Builder, Task 1.8): its
| name, the library indicators it reports (with who enters each) and the bank
| questions it asks. The MEAL Manager edits; the others read. Every tick is
| saved at once and marks the template "unapplied"; a sticky bar then asks
| whether the change reaches new report templates only or the running ones too.
*/
new #[Layout('layouts::desk'), Title('titles.program_template')] class extends Component
{
    #[Locked]
    public int $programTemplateId;

    public string $name = '';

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
    }

    #[Computed]
    public function template(): ProgramTemplate
    {
        return ProgramTemplate::query()->with(['program', 'indicators', 'questions', 'fields'])->findOrFail($this->programTemplateId);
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

    public function duplicate(): void
    {
        $copy = app(DuplicateProgramTemplate::class)->handle($this->template);

        Flux::toast(variant: 'success', text: __('program_templates.show.duplicated'));

        $this->redirectRoute('report-templates.library.show', $copy, navigate: true);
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
        unset($this->template, $this->indicatorOptions, $this->questionOptions, $this->fileTypeOptions, $this->runningCount);
    }
};
?>

@php
    $template = $this->template;
    $chosenIndicators = $template->indicators->keyBy('id');
    $chosenQuestions = $template->questions->keyBy('id');
    $canManage = $this->canManage;
@endphp

<div class="flex flex-col gap-5 pb-24" data-program-template-show>
    <x-ui.detail-header
        :back="\App\Support\BackUrl::for(route('report-templates.library.index'))"
        :breadcrumbs="[['label' => __('titles.library'), 'url' => route('report-templates.library.index')], ['label' => $template->name]]"
        :title="$template->name"
        :subtitle="$template->program->name"
        data-program-template-name
    >
        @if ($canManage)
            <x-slot:actions>
                <x-ui.button icon="document-duplicate" wire:click="duplicate" data-test="duplicate-program-template">{{ __('program_templates.show.duplicate') }}</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.detail-header>

    @if ($canManage)
        <form wire:submit="saveName" class="flex max-w-xl flex-wrap items-end gap-2">
            <x-ui.form-input wire:model="name" :label="__('program_templates.show.name')" maxlength="150" class="min-w-60 flex-1" data-test="program-template-name-input" />
            <x-ui.button type="submit" data-test="save-program-template-name">{{ __('program_templates.show.rename') }}</x-ui.button>
        </form>
    @else
        <p class="type-meta text-secondary-medium dark:text-ink-muted" data-test="program-template-read-only">{{ __('program_templates.show.read_only') }}</p>
    @endif

    <x-ui.panel :title="__('program_templates.show.indicators')" :count="$chosenIndicators->count()" data-test="program-template-indicators">
        <p class="px-4 pt-3 type-meta text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.indicators_help') }}</p>
        @if ($this->indicatorOptions->isEmpty())
            <p class="px-4 py-4 text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.indicators_empty') }}</p>
        @else
            <ul class="divide-y divide-secondary-soft dark:divide-line">
                @foreach ($this->indicatorOptions as $indicator)
                    @php
                        $isChosen = $chosenIndicators->has($indicator->id);
                        $enteredBy = $isChosen ? $chosenIndicators->get($indicator->id)->pivot->entered_by : $indicator->collected_by->value;
                        $indicatorName = app()->getLocale() === 'ar' || blank($indicator->name_en) ? $indicator->name_ar : $indicator->name_en;
                    @endphp
                    <li wire:key="pt-indicator-{{ $indicator->id }}-{{ $checkboxRevision }}" class="flex flex-wrap items-center gap-3 px-4 py-3" data-library-indicator="{{ $indicator->id }}">
                        <input
                            type="checkbox"
                            id="pt-indicator-{{ $indicator->id }}"
                            class="size-5 shrink-0 accent-primary"
                            @checked($isChosen)
                            @disabled(! $canManage)
                            wire:click="toggleIndicator({{ $indicator->id }})"
                            aria-label="{{ __('program_templates.show.tick', ['name' => $indicatorName]) }}"
                            data-test="toggle-indicator"
                        >
                        <label for="pt-indicator-{{ $indicator->id }}" class="min-w-48 flex-1 text-[15px] leading-snug break-words" dir="auto">
                            <span class="font-mono text-xs text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $indicator->code }}</span>
                            {{ $indicatorName }}
                        </label>
                        @if ($isChosen)
                            <div class="flex items-center gap-2 text-sm">
                                <span class="text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.entered_by') }}</span>
                                <select
                                    class="min-h-10 rounded-lg border border-secondary-light bg-white px-2 text-sm dark:border-line-strong dark:bg-surface-2"
                                    wire:change="setEnteredBy({{ $indicator->id }}, $event.target.value)"
                                    @disabled(! $canManage)
                                    aria-label="{{ __('program_templates.show.entered_by') }}"
                                    data-test="entered-by"
                                >
                                    @foreach (IndicatorCollector::cases() as $collector)
                                        <option value="{{ $collector->value }}" @selected($enteredBy === $collector->value)>{{ $collector->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.panel>

    <x-ui.panel :title="__('program_templates.show.questions')" :count="$chosenQuestions->count()" data-test="program-template-questions">
        <p class="px-4 pt-3 type-meta text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.questions_help') }}</p>
        @if ($this->questionOptions->isEmpty())
            <p class="px-4 py-4 text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.questions_empty') }}</p>
        @else
            <ul class="divide-y divide-secondary-soft dark:divide-line">
                @foreach ($this->questionOptions as $question)
                    <li wire:key="pt-question-{{ $question->id }}-{{ $checkboxRevision }}" class="flex items-start gap-3 px-4 py-3" data-bank-question="{{ $question->id }}">
                        <input
                            type="checkbox"
                            id="pt-question-{{ $question->id }}"
                            class="mt-0.5 size-5 shrink-0 accent-primary"
                            @checked($chosenQuestions->has($question->id))
                            @disabled(! $canManage)
                            wire:click="toggleQuestion({{ $question->id }})"
                            aria-label="{{ __('program_templates.show.tick', ['name' => \Illuminate\Support\Str::limit($question->localizedText(), 80)]) }}"
                            data-test="toggle-question"
                        >
                        <label for="pt-question-{{ $question->id }}" class="min-w-0 flex-1 text-[15px] leading-snug break-words" dir="auto">
                            {{ $question->localizedText() }}
                            <span class="type-meta ms-2 text-secondary-medium dark:text-ink-muted">{{ $question->frequency->label() }}</span>
                        </label>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.panel>

    <details class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="program-template-supporting-files">
        <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 px-4 py-3">
            <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('program_templates.show.supporting_files') }} <span class="type-meta ms-1 text-secondary-medium dark:text-ink-muted">{{ $template->requiredFileTypes->count() }}</span></span>
            <flux:icon.chevron-down variant="micro" class="size-4 text-secondary-medium transition group-open:rotate-180 dark:text-ink-muted" aria-hidden="true" />
        </summary>
        <div class="flex flex-col gap-3 border-t border-panel-border px-4 py-4">
            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_help') }}</p>

            @php
                $chosenFileTypes = $template->requiredFileTypes->modelKeys();
            @endphp
            @forelse ($this->fileTypeOptions as $fileType)
                <label class="flex items-center gap-3 text-[15px]" wire:key="pt-file-type-{{ $fileType->id }}-{{ $checkboxRevision }}">
                    <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked(in_array($fileType->id, $chosenFileTypes, true)) @disabled(! $canManage) wire:click="toggleFileType({{ $fileType->id }})" data-test="toggle-file-type">
                    <span dir="auto">{{ $fileType->localizedName() }}</span>
                    @unless ($fileType->is_active)
                        <span class="type-meta text-secondary-medium dark:text-ink-muted" data-test="file-type-switched-off">{{ __('program_templates.show.supporting_files_switched_off') }}</span>
                    @endunless
                </label>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_empty') }}</p>
            @endforelse
        </div>
    </details>

    <details class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="program-template-beneficiaries">
        <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 px-4 py-3">
            <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('program_templates.show.beneficiaries') }}</span>
            <flux:icon.chevron-down variant="micro" class="size-4 text-secondary-medium transition group-open:rotate-180 dark:text-ink-muted" aria-hidden="true" />
        </summary>
        <div class="flex flex-col gap-3 border-t border-panel-border px-4 py-4">
            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.beneficiaries_help') }}</p>

            <label class="flex items-center gap-3 text-[15px]" wire:key="pt-tracks-people-reached-{{ $checkboxRevision }}">
                <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked($template->tracks_people_reached) @disabled(! $canManage) wire:click="toggleTracksPeopleReached" data-test="toggle-tracks-people-reached">
                {{ __('program_templates.show.tracks_people_reached') }}
            </label>

            <label class="flex items-center gap-3 text-[15px]" wire:key="pt-splits-by-age-{{ $checkboxRevision }}">
                <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked($template->splits_by_age) @disabled(! $canManage) wire:click="toggleSplitsByAge" data-test="toggle-splits-by-age">
                {{ __('program_templates.show.splits_by_age') }}
            </label>

            @if ($template->splits_by_age)
                @if ($canManage)
                    <form wire:submit="saveAgeGroups" class="flex max-w-xl flex-wrap items-end gap-2">
                        <x-ui.form-input wire:model="ageGroups" :label="__('program_templates.show.age_groups')" maxlength="300" class="min-w-60 flex-1" data-test="age-groups-input" />
                        <x-ui.button type="submit" data-test="save-age-groups">{{ __('program_templates.show.save_age_groups') }}</x-ui.button>
                    </form>
                @else
                    <p class="text-[15px]" dir="auto" data-test="age-groups-read-only">{{ implode(' · ', \App\Support\Reporting\BeneficiaryLayout::forTemplate($template)['age_groups'] ?? []) }}</p>
                @endif
            @endif
            @error('ageGroups')
                <p class="text-sm font-semibold text-status-critical" role="alert" data-test="age-groups-error">{{ $message }}</p>
            @enderror
        </div>
    </details>

    <details class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" data-test="program-template-fields">
        <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 px-4 py-3">
            <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('extra_fields.library.heading') }} <span class="type-meta ms-1 text-secondary-medium dark:text-ink-muted">{{ $template->fields->count() }}</span></span>
            <flux:icon.chevron-down variant="micro" class="size-4 text-secondary-medium transition group-open:rotate-180 dark:text-ink-muted" aria-hidden="true" />
        </summary>
        <div class="flex flex-col gap-3 border-t border-panel-border px-4 py-4">
            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('extra_fields.library.help') }}</p>

            @forelse ($template->fields as $field)
                <div wire:key="pt-field-{{ $field->id }}" class="flex flex-wrap items-center gap-2 border-b border-panel-border pb-2 text-[15px]" data-program-template-field="{{ $field->id }}">
                    <span class="min-w-48 flex-1 break-words" dir="auto">{{ $field->localizedLabel() }}</span>
                    <span class="type-meta text-secondary-medium dark:text-ink-muted">{{ $field->type->label() }} · {{ $field->frequency->label() }}@if ($field->is_required) · {{ __('extra_fields.library.required') }}@endif</span>
                    @if ($canManage)
                        <x-ui.button wire:click="removeField({{ $field->id }})" wire:confirm="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" aria-label="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" data-test="remove-field">{{ __('extra_fields.library.remove_button') }}</x-ui.button>
                    @endif
                </div>
            @empty
                <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="program-template-fields-empty">{{ __('extra_fields.library.empty') }}</p>
            @endforelse

            @if ($canManage)
                <form wire:submit="addField" class="flex max-w-xl flex-col gap-3" data-test="add-field-form">
                    <div class="flex flex-wrap gap-2">
                        <x-ui.form-input wire:model="fieldLabelEn" :label="__('extra_fields.library.label_en')" maxlength="150" class="min-w-48 flex-1" data-test="field-label-en" />
                        <x-ui.form-input wire:model="fieldLabelAr" :label="__('extra_fields.library.label_ar')" maxlength="150" class="min-w-48 flex-1" dir="rtl" data-test="field-label-ar" />
                    </div>
                    <div class="flex flex-wrap items-end gap-3 text-sm">
                        <label class="flex flex-col gap-1">{{ __('extra_fields.library.type') }}
                            <select wire:model.live="fieldType" class="min-h-10 rounded-lg border border-secondary-light bg-white px-2 dark:border-line-strong dark:bg-surface-2" data-test="field-type">
                                @foreach (ExtraFieldType::cases() as $type)
                                    <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex flex-col gap-1">{{ __('extra_fields.library.frequency') }}
                            <select wire:model="fieldFrequency" class="min-h-10 rounded-lg border border-secondary-light bg-white px-2 dark:border-line-strong dark:bg-surface-2" data-test="field-frequency">
                                @foreach (NarrativeQuestionFrequency::cases() as $frequency)
                                    <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex min-h-10 items-center gap-2">
                            <input type="checkbox" wire:model="fieldRequired" class="size-5 shrink-0 accent-primary" data-test="field-required">
                            {{ __('extra_fields.library.required') }}
                        </label>
                    </div>
                    @if ($fieldType === 'choice')
                        <label class="flex flex-col gap-1 text-sm">{{ __('extra_fields.library.choices') }}
                            <textarea wire:model="fieldChoices" rows="3" dir="auto" class="rounded-lg border border-secondary-light bg-white px-2 py-1.5 dark:border-line-strong dark:bg-surface-2" data-test="field-choices"></textarea>
                        </label>
                        @error('fieldChoices')
                            <p class="text-sm font-semibold text-status-critical" role="alert" data-test="field-choices-error">{{ $message }}</p>
                        @enderror
                    @endif
                    @error('fieldLabelAr')
                        <p class="text-sm font-semibold text-status-critical" role="alert" data-test="field-error">{{ $message }}</p>
                    @enderror
                    <div>
                        <x-ui.button type="submit" data-test="add-field">{{ __('extra_fields.library.add') }}</x-ui.button>
                    </div>
                </form>
            @endif
        </div>
    </details>

    @if ($canManage && $template->has_unapplied_changes)
        <div class="fixed inset-x-0 bottom-0 z-30 border-t border-panel-border bg-white px-4 py-3 shadow-raised dark:bg-surface-1" role="region" aria-label="{{ __('program_templates.show.apply_label') }}" data-test="apply-bar">
            <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-3">
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('program_templates.show.apply_label') }}</p>
                <x-ui.button wire:click="apply(false)" data-test="apply-new-only">{{ __('program_templates.show.apply_new_only') }}</x-ui.button>
                <x-ui.button tone="primary" wire:click="apply(true)" data-test="apply-running">{{ __('program_templates.show.apply_running', ['count' => $this->runningCount]) }}</x-ui.button>
                <p class="type-meta basis-full text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.running_note') }}</p>
            </div>
        </div>
    @endif
</div>
