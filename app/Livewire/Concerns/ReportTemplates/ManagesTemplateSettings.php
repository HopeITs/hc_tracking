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
 * confirmed template. The age groups are never set here: they belong to the
 * program template.
 *
 * Used by report-templates/show only; the page provides `reportTemplate`,
 * `authorizeTemplate()` and `notifyTemplateChanged()` (ManagesTemplateLines).
 *
 * @property-read ReportTemplate $reportTemplate
 * @property-read Collection<int, ReportTemplateField> $templateFields  #[Computed] templateFields()
 * @property-read Collection<int, EvidenceType> $templateFileTypeOptions  #[Computed] templateFileTypeOptions()
 * @property-read list<int> $templateChosenFileTypeIds  #[Computed] templateChosenFileTypeIds()
 */
trait ManagesTemplateSettings
{
    #[Locked]
    public ?int $editingTemplateFieldId = null;

    public string $fieldLabelEn = '';

    public string $fieldLabelAr = '';

    public string $fieldType = 'short_text';

    public string $fieldFrequency = 'monthly';

    public bool $fieldRequired = false;

    public string $fieldChoices = '';

    /**
     * Bumped when a tick is refused. The file kind checkboxes carry it in
     * their wire:key, so the refused one is rendered anew: morphing keeps the
     * `checked` attribute, which never changed, and would leave the box
     * looking unticked while the kind stays required.
     */
    public int $templateFileTypesRevision = 0;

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

    public function toggleTemplatePeopleReached(): void
    {
        $template = $this->authorizeTemplate('manage');

        $this->saveTemplateBeneficiaries($template, ! $template->tracks_people_reached, $template->splits_by_age);
    }

    public function toggleTemplateSplitsByAge(): void
    {
        $template = $this->authorizeTemplate('manage');

        $this->saveTemplateBeneficiaries($template, $template->tracks_people_reached, ! $template->splits_by_age);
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

    public function saveTemplateField(): void
    {
        $template = $this->authorizeTemplate('manage');
        $this->resetErrorBag(['fieldLabelAr', 'fieldChoices', 'fieldType']);

        try {
            $field = app(SaveReportTemplateField::class)->handle($template, $this->editingTemplateFieldId, [
                'label_en' => $this->fieldLabelEn,
                'label_ar' => $this->fieldLabelAr,
                'type' => $this->fieldType,
                'frequency' => $this->fieldFrequency,
                'is_required' => $this->fieldRequired,
                'options' => preg_split('/\R/u', $this->fieldChoices) ?: [],
            ]);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $key = isset($errors['options']) ? 'fieldChoices' : (isset($errors['type']) ? 'fieldType' : 'fieldLabelAr');
            $this->addError($key, (string) collect($errors)->flatten()->first());

            return;
        } catch (ModelNotFoundException) {
            $this->resetTemplateFieldForm();
            $this->templateFieldMissing();

            return;
        }

        $this->resetTemplateFieldForm();

        if (SaveReportTemplateField::changed($field)) {
            $this->notifyTemplateChanged($template, 'field_saved');
        }

        $this->forgetTemplateSettings();

        Flux::toast(variant: 'success', text: __('report_templates.settings.field_saved'));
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
        }

        $this->forgetTemplateSettings();
    }

    public function removeTemplateField(int $fieldId): void
    {
        $template = $this->authorizeTemplate('manage');

        try {
            app(RemoveReportTemplateField::class)->handle($template, $fieldId);
        } catch (ModelNotFoundException) {
            $this->templateFieldMissing();

            return;
        }

        if ($this->editingTemplateFieldId === $fieldId) {
            $this->resetTemplateFieldForm();
        }

        $this->notifyTemplateChanged($template, 'field_removed');
        $this->forgetTemplateSettings();

        Flux::toast(variant: 'success', text: __('report_templates.settings.field_removed'));
    }

    /**
     * Tick or untick one kind of supporting file; the last kind stays.
     */
    public function toggleTemplateFileType(int $evidenceTypeId): void
    {
        $template = $this->authorizeTemplate('manage');
        $this->resetErrorBag('fileTypes');

        $chosen = $this->templateChosenFileTypeIds;
        $chosen = in_array($evidenceTypeId, $chosen, true)
            ? array_values(array_diff($chosen, [$evidenceTypeId]))
            : [...$chosen, $evidenceTypeId];

        try {
            $changed = app(SaveReportTemplateFileTypes::class)->handle($template, $chosen);
        } catch (ValidationException $exception) {
            $this->addError('fileTypes', (string) collect($exception->errors())->flatten()->first());
            $this->templateFileTypesRevision++;
            $this->forgetTemplateSettings();

            return;
        }

        if ($changed) {
            $this->notifyTemplateChanged($template, 'file_types_saved');
        }

        $this->forgetTemplateSettings();
    }

    private function saveTemplateBeneficiaries(ReportTemplate $template, bool $tracksPeopleReached, bool $splitsByAge): void
    {
        if (app(SaveReportTemplateBeneficiarySettings::class)->handle($template, $tracksPeopleReached, $splitsByAge)) {
            $this->notifyTemplateChanged($template, 'beneficiaries_changed');
        }

        $this->forgetTemplateSettings();
    }

    private function resetTemplateFieldForm(): void
    {
        $this->editingTemplateFieldId = null;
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
        unset($this->reportTemplate, $this->templateFields, $this->templateFileTypeOptions, $this->templateChosenFileTypeIds, $this->templateCalendar, $this->monthPreview, $this->calendarGrid);
    }
}
