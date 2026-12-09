<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Actions\ReportTemplates\MoveReportTemplateField;
use App\Actions\ReportTemplates\RemoveReportTemplateField;
use App\Actions\ReportTemplates\SaveReportTemplateBeneficiarySettings;
use App\Actions\ReportTemplates\SaveReportTemplateField;
use App\Actions\ReportTemplates\SaveReportTemplateFileTypes;
use App\Enums\ExtraFieldType;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\EvidenceType;
use App\Models\ProgramTemplate;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Support\Reporting\BeneficiaryLayout;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The builder sections of a report template's own page (Task 2.7): the
 * beneficiaries table settings, the extra fields and the required kinds of
 * supporting file. Every write goes through the Task 2.1, 2.2 and 2.4 actions,
 * which authorize `manage` themselves; this trait turns their refusals into
 * field errors and toasts and tells the people of the place once per save on a
 * confirmed template. The age groups start from the program template and
 * may be picked and added to here (Rami's notes, 2026-12-04).
 *
 * Every write is private and runs only from the confirm dialog of
 * EditsTemplateSections (Edit → Save → Confirm); moving a field is the one
 * write that applies at once, with a toast.
 *
 * Used by report-templates/show only; the page provides `reportTemplate`,
 * `authorizeTemplate()` and `notifyTemplateChanged()` (ManagesTemplateLines).
 *
 * @property-read ReportTemplate $reportTemplate
 * @property-read Collection<int, ReportTemplateField> $templateFields  #[Computed] templateFields()
 * @property-read Collection<int, EvidenceType> $templateFileTypeOptions  #[Computed] templateFileTypeOptions()
 * @property-read list<int> $templateChosenFileTypeIds  #[Computed] templateChosenFileTypeIds()
 * @property-read array<int, array{is_required: bool, instruction: string|null}> $templateFileTypeSettings  #[Computed] templateFileTypeSettings()
 */
trait ManagesTemplateSettings
{
    #[Locked]
    public ?int $editingTemplateFieldId = null;

    /** The edited field's SaveReportTemplateField::versionOf() as the form read it; a save after another tab's edit is stale. */
    #[Locked]
    public string $templateFieldVersion = '';

    public string $fieldLabelEn = '';

    public string $fieldLabelAr = '';

    public string $fieldType = 'short_text';

    public string $fieldFrequency = 'monthly';

    public bool $fieldRequired = false;

    public string $fieldChoices = '';

    /**
     * The current extra fields in the order MEAL set, monthly before quarter end.
     *
     * @return Collection<int, ReportTemplateField>
     */
    #[Computed]
    public function templateFields(): Collection
    {
        return $this->reportTemplate->fields()->current()->get();
    }

    /**
     * The active evidence types plus any the template already requires.
     *
     * @return Collection<int, EvidenceType>
     */
    #[Computed]
    public function templateFileTypeOptions(): Collection
    {
        return EvidenceType::query()
            ->where(fn ($query) => $query->active()->orWhereIn('id', $this->templateChosenFileTypeIds))
            ->ordered()
            ->get();
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function templateChosenFileTypeIds(): array
    {
        return array_values($this->reportTemplate->requiredFileTypes()->pluck('evidence_types.id')->map(intval(...))->all());
    }

    /**
     * Each chosen kind's setting: required or optional, and the note for the
     * center, by evidence type id.
     *
     * @return array<int, array{is_required: bool, instruction: string|null}>
     */
    #[Computed]
    public function templateFileTypeSettings(): array
    {
        return $this->reportTemplate->fileKindSettings();
    }

    /**
     * What the age groups line says: the groups the program template sets and
     * the name of that template when there is one.
     *
     * @return array{groups: list<string>, isDefault: bool, programTemplate: string|null}
     */
    public function templateAgeGroups(): array
    {
        $template = $this->reportTemplate;

        return [
            'groups' => BeneficiaryLayout::forTemplate($template)['age_groups'] ?? [],
            'isDefault' => ($template->age_groups ?? []) === [],
            'programTemplate' => $template->program_template_id === null ? null : ProgramTemplate::query()->whereKey($template->program_template_id)->value('name'),
        ];
    }

    public function editTemplateField(int $fieldId): void
    {
        $template = $this->authorizeTemplate('manage');
        $field = $template->fields()->current()->whereKey($fieldId)->first();

        if ($field === null) {
            $this->templateFieldMissing();

            return;
        }

        $this->resetValidation();
        $this->editingTemplateFieldId = $field->id;
        $this->templateFieldVersion = SaveReportTemplateField::versionOf($field);
        $this->fieldLabelEn = $field->label_en;
        $this->fieldLabelAr = $field->label_ar;
        $this->fieldType = $field->type->value;
        $this->fieldFrequency = $field->frequency->value;
        $this->fieldRequired = $field->is_required;
        $this->fieldChoices = implode("\n", $field->options ?? []);
    }

    public function cancelTemplateFieldEdit(): void
    {
        $this->resetTemplateFieldForm();
    }

    /**
     * Write the field form (from the confirm dialog).
     */
    private function applyTemplateField(ReportTemplate $template): bool
    {
        $this->resetErrorBag(['fieldLabelAr', 'fieldChoices', 'fieldType']);

        try {
            $field = app(SaveReportTemplateField::class)->handle($template, $this->editingTemplateFieldId, $this->templateFieldInput(), $this->editingTemplateFieldId === null ? null : $this->templateFieldVersion);
        } catch (ValidationException $exception) {
            $this->showTemplateFieldErrors($exception);

            return false;
        } catch (ModelNotFoundException) {
            $this->resetTemplateFieldForm();
            $this->templateFieldMissing();

            return false;
        }

        $this->resetTemplateFieldForm();

        if (SaveReportTemplateField::changed($field)) {
            $this->notifyTemplateChanged($template, 'field_saved');
        }

        $this->forgetTemplateSettings();

        return true;
    }

    /**
     * @param  'up'|'down'|string  $direction
     */
    public function moveTemplateField(int $fieldId, string $direction): void
    {
        $template = $this->authorizeTemplate('manage');
        $direction = $direction === 'up' ? 'up' : 'down';

        try {
            $moved = app(MoveReportTemplateField::class)->handle($template, $fieldId, $direction);
        } catch (ModelNotFoundException) {
            $this->templateFieldMissing();

            return;
        }

        if ($moved) {
            $this->notifyTemplateChanged($template, 'field_moved');
            Flux::toast(variant: 'success', text: __('report_templates.save.order_saved'));
        }

        $this->forgetTemplateSettings();
    }

    /**
     * Take a field off the template (from the confirm dialog).
     */
    private function applyTemplateFieldRemoval(ReportTemplate $template, int $fieldId): bool
    {
        try {
            app(RemoveReportTemplateField::class)->handle($template, $fieldId);
        } catch (ModelNotFoundException) {
            $this->templateFieldMissing();

            return false;
        }

        if ($this->editingTemplateFieldId === $fieldId) {
            $this->resetTemplateFieldForm();
        }

        $this->notifyTemplateChanged($template, 'field_removed');
        $this->forgetTemplateSettings();

        return true;
    }

    /**
     * Write the ticked kinds of supporting file (from the confirm dialog);
     * the last kind stays.
     */
    private function applyTemplateFileTypes(ReportTemplate $template): bool
    {
        $this->resetErrorBag('fileTypes');

        try {
            $ids = array_values(array_unique(array_map(intval(...), $this->draftFileTypeIds)));
            $settings = [];

            foreach ($ids as $id) {
                $settings[$id] = ['is_required' => ($this->draftFileRequired[$id] ?? '1') !== '0', 'instruction' => (string) ($this->draftFileInstructions[$id] ?? '')];
            }

            $changed = app(SaveReportTemplateFileTypes::class)->handle($template, $ids, $settings);
        } catch (ValidationException $exception) {
            $this->addError('fileTypes', (string) collect($exception->errors())->flatten()->first());
            $this->forgetTemplateSettings();

            return false;
        }

        if ($changed) {
            $this->notifyTemplateChanged($template, 'file_types_saved');
        }

        $this->forgetTemplateSettings();

        return true;
    }

    /**
     * Write the beneficiaries table switches (from the confirm dialog).
     */
    private function applyTemplateBeneficiaries(ReportTemplate $template): bool
    {
        try {
            $changed = app(SaveReportTemplateBeneficiarySettings::class)->handle($template, $this->draftTracksPeopleReached, $this->draftSplitsByAge, $this->draftAgeGroups);
        } catch (ValidationException $exception) {
            $this->addError('ageGroups', (string) collect($exception->errors())->flatten()->first());

            return false;
        }

        if ($changed) {
            $this->notifyTemplateChanged($template, 'beneficiaries_changed');
        }

        $this->forgetTemplateSettings();

        return true;
    }

    /**
     * The field form as the actions take it.
     *
     * @return array{label_en: string, label_ar: string, type: string, frequency: string, is_required: bool, options: list<string>}
     */
    private function templateFieldInput(): array
    {
        return [
            'label_en' => $this->fieldLabelEn,
            'label_ar' => $this->fieldLabelAr,
            'type' => $this->fieldType,
            'frequency' => $this->fieldFrequency,
            'is_required' => $this->fieldRequired,
            'options' => preg_split('/\R/u', $this->fieldChoices) ?: [],
        ];
    }

    /**
     * One refusal of the field form, under the input it is about; a field
     * changed meanwhile closes the form with a toast.
     */
    private function showTemplateFieldErrors(ValidationException $exception): void
    {
        $errors = $exception->errors();

        if (isset($errors['field'])) {
            $this->resetTemplateFieldForm();
            $this->templateFieldMissing();

            return;
        }

        $key = isset($errors['options']) ? 'fieldChoices' : (isset($errors['type']) ? 'fieldType' : 'fieldLabelAr');
        $this->addError($key, (string) collect($errors)->flatten()->first());
    }

    private function resetTemplateFieldForm(): void
    {
        $this->editingTemplateFieldId = null;
        $this->templateFieldVersion = '';
        $this->fieldLabelEn = '';
        $this->fieldLabelAr = '';
        $this->fieldType = ExtraFieldType::ShortText->value;
        $this->fieldFrequency = NarrativeQuestionFrequency::Monthly->value;
        $this->fieldRequired = false;
        $this->fieldChoices = '';
        $this->resetValidation();
    }

    private function templateFieldMissing(): void
    {
        $this->forgetTemplateSettings();

        Flux::toast(variant: 'danger', text: __('extra_fields.stale'));
    }

    private function forgetTemplateSettings(): void
    {
        unset($this->reportTemplate, $this->templateFields, $this->templateFileTypeOptions, $this->templateChosenFileTypeIds, $this->templateFileTypeSettings, $this->templateCalendar, $this->monthPreview, $this->calendarGrid);
    }
}
