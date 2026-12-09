<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Actions\EvidenceTypes\SaveEvidenceType;
use App\Actions\ReportTemplates\SaveReportTemplateBeneficiarySettings;
use App\Actions\ReportTemplates\SaveReportTemplateField;
use App\Enums\ExtraFieldType;
use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\EvidenceType;
use App\Models\MonthlyReport;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\ExtraFieldInput;
use App\Support\Reporting\BeneficiaryLayout;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Edit → Save → Confirm on a report template's page (Rami's notes,
 * 2026-12-04). A builder card (beneficiaries, supporting files, who fills
 * the report, extra fields) reads as facts until the MEAL Manager presses
 * Edit. Edits are kept as drafts on the page; Save lists what changes, which
 * reports still in draft follow it and who is told, and only Confirm writes
 * through the actions. A save that changes nothing closes the card with a
 * toast and asks nothing.
 *
 * The writes themselves live in ManagesTemplateSettings and
 * ManagesTemplateFillers (`applyTemplate*()`), private so the browser can
 * never skip the confirmation. Used by report-templates/show only.
 *
 * @property-read ReportTemplate $reportTemplate
 * @property-read list<string> $templateDraftMonths  #[Computed] templateDraftMonths()
 * @property-read array{name: string|null, source: 'place'|'city'|'none', userId: int|null} $templateReviewer  #[Computed] templateReviewer() of ManagesTemplateFillers
 */
trait EditsTemplateSections
{
    /** @var list<string> */
    public const array EDITABLE_TEMPLATE_SECTIONS = ['beneficiaries', 'files', 'fillers', 'fields'];

    /** The card in edit mode: one of EDITABLE_TEMPLATE_SECTIONS, or '' for none. */
    #[Locked]
    public string $editingTemplateSection = '';

    public bool $draftTracksPeopleReached = false;

    public bool $draftSplitsByAge = false;

    /** @var list<string> the age groups ticked or added in the Beneficiaries card */
    public array $draftAgeGroups = [];

    public string $newAgeGroup = '';

    /** @var list<string> the evidence type ids ticked in the Supporting files card */
    public array $draftFileTypeIds = [];

    /** @var array<int|string, string> by evidence type id: '1' required, '0' optional (radio values) */
    public array $draftFileRequired = [];

    /** @var array<int|string, string> by evidence type id: the note for the center */
    public array $draftFileInstructions = [];

    public string $newFileKindEn = '';

    public string $newFileKindAr = '';

    public bool $showTemplateSaveModal = false;

    /** What Confirm saves: a section key, 'field' or 'remove-field'. */
    #[Locked]
    public string $templateSaveTarget = '';

    #[Locked]
    public ?int $templateSaveFieldId = null;

    /** @var list<string> the changes the confirm dialog lists */
    #[Locked]
    public array $templateSaveChanges = [];

    /**
     * The months of this template's reports still in draft, oldest first:
     * the ones a change reaches.
     *
     * @return list<string>
     */
    #[Computed]
    public function templateDraftMonths(): array
    {
        return array_values(MonthlyReport::query()
            ->where('report_template_id', $this->reportTemplateId)
            ->where('status', MonthlyReportStatus::Draft->value)
            ->orderBy('period')
            ->pluck('period')
            ->map(fn (mixed $period): string => CarbonImmutable::parse((string) $period)->translatedFormat('M Y'))
            ->all());
    }

    public function editTemplateSection(string $section): void
    {
        $template = $this->authorizeTemplate('manage');

        if (! in_array($section, self::EDITABLE_TEMPLATE_SECTIONS, true)) {
            return;
        }

        $this->discardTemplateDrafts();
        $this->editingTemplateSection = $section;
        $this->draftTracksPeopleReached = $template->tracks_people_reached;
        $this->draftSplitsByAge = $template->splits_by_age;
        $this->draftAgeGroups = $this->storedAgeGroups($template);
        $this->draftFileTypeIds = array_map(strval(...), $this->templateChosenFileTypeIds);
        $settings = $this->templateFileTypeSettings;
        $this->draftFileRequired = array_map(fn (array $setting): string => $setting['is_required'] ? '1' : '0', $settings);
        $this->draftFileInstructions = array_map(fn (array $setting): string => (string) $setting['instruction'], $settings);
    }

    /**
     * Add a new kind of supporting file to the shared list (the evidence
     * types of Admin) from the Supporting files card, and tick it here. It
     * is required by this template only once the card is saved.
     */
    public function addTemplateFileKind(): void
    {
        $this->authorizeTemplate('manage');
        $this->resetErrorBag(['newFileKindAr', 'newFileKindEn']);

        try {
            $kind = app(SaveEvidenceType::class)->handle(null, ['name_ar' => $this->newFileKindAr, 'name_en' => $this->newFileKindEn]);
        } catch (ValidationException $exception) {
            $this->addError('newFileKindAr', (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->newFileKindEn = '';
        $this->newFileKindAr = '';
        $this->draftFileTypeIds[] = (string) $kind->id;
        $this->draftFileRequired[$kind->id] = '1';
        $this->draftFileInstructions[$kind->id] = '';
        unset($this->templateFileTypeOptions);

        Flux::toast(variant: 'success', text: __('report_templates.files.kind_added', ['name' => $kind->localizedName()]));
    }

    /**
     * Add one of the MEAL Manager's own age groups (e.g. 15–19) to the
     * Beneficiaries card being edited, written the standard way (a typed
     * "0-5" is the standard "0–5", not a second copy of it).
     */
    public function addAgeGroup(): void
    {
        $this->authorizeTemplate('manage');
        $this->resetErrorBag('ageGroups');
        $group = SaveReportTemplateBeneficiarySettings::normaliseGroup($this->newAgeGroup);

        if ($group === '') {
            return;
        }

        if (mb_strlen($group) > SaveReportTemplateBeneficiarySettings::MaxGroupLength) {
            $this->addError('ageGroups', __('report_templates.age_groups.too_long', ['max' => SaveReportTemplateBeneficiarySettings::MaxGroupLength]));

            return;
        }

        if (! in_array($group, array_map(fn (mixed $kept): string => SaveReportTemplateBeneficiarySettings::normaliseGroup((string) $kept), $this->draftAgeGroups), true)) {
            $this->draftAgeGroups[] = $group;
        }

        $this->newAgeGroup = '';
    }

    public function removeAgeGroup(string $group): void
    {
        $this->draftAgeGroups = array_values(array_filter($this->draftAgeGroups, fn (string $kept): bool => $kept !== $group));
    }

    public function cancelTemplateSection(): void
    {
        $this->discardTemplateDrafts();
        $this->editingTemplateSection = '';
    }

    /**
     * Save in the card being edited: list its changes in the confirm dialog,
     * or close the card when nothing changed.
     */
    public function askSaveTemplateSection(): void
    {
        $template = $this->authorizeTemplate('manage');
        $this->resetValidation();

        $changes = match ($this->editingTemplateSection) {
            'beneficiaries' => $this->beneficiaryChanges($template),
            'files' => $this->fileTypeChanges(),
            'fillers' => $this->fillerChanges($template),
            default => null,
        };

        if ($changes === null) {
            return;
        }

        if ($changes === []) {
            $this->cancelTemplateSection();
            Flux::toast(text: __('report_templates.save.nothing_changed'));

            return;
        }

        $this->openTemplateSaveModal($this->editingTemplateSection, $changes);
    }

    /**
     * "Save the field" in the Extra fields card: checked first, so the
     * dialog never confirms a field that would be refused.
     */
    public function askSaveTemplateField(): void
    {
        $template = $this->authorizeTemplate('manage');
        $this->resetErrorBag(['fieldLabelAr', 'fieldChoices', 'fieldType']);

        try {
            $validated = ExtraFieldInput::validate($this->templateFieldInput());
        } catch (ValidationException $exception) {
            $this->showTemplateFieldErrors($exception);

            return;
        }

        $field = $this->editingTemplateFieldId === null ? null : $template->fields()->current()->whereKey($this->editingTemplateFieldId)->first();

        if ($this->editingTemplateFieldId !== null && ($field === null || ! hash_equals(SaveReportTemplateField::versionOf($field), $this->templateFieldVersion))) {
            $this->resetTemplateFieldForm();
            $this->templateFieldMissing();

            return;
        }

        if ($field !== null && SaveReportTemplateField::shapeLocked($field, $validated)) {
            $this->addError('fieldType', __('extra_fields.locked'));

            return;
        }

        $label = $validated['label_en'] ?: $validated['label_ar'];

        if ($field !== null && ! $field->fill($validated)->isDirty()) {
            $this->resetTemplateFieldForm();
            Flux::toast(text: __('report_templates.save.nothing_changed'));

            return;
        }

        $this->openTemplateSaveModal('field', [$field === null
            ? __('report_templates.save.change_field_added', [
                'label' => $label,
                'type' => ExtraFieldType::from($validated['type'])->label(),
                'when' => NarrativeQuestionFrequency::from($validated['frequency'])->label(),
            ])
            : __('report_templates.save.change_field_edited', ['label' => $label])]);
    }

    public function askRemoveTemplateField(int $fieldId): void
    {
        $template = $this->authorizeTemplate('manage');
        $field = $template->fields()->current()->whereKey($fieldId)->first();

        if ($field === null) {
            $this->templateFieldMissing();

            return;
        }

        $this->openTemplateSaveModal('remove-field', [__('report_templates.save.change_field_removed', ['label' => $field->localizedLabel()])], $field->id);
    }

    public function closeTemplateSaveModal(): void
    {
        $this->showTemplateSaveModal = false;
        $this->templateSaveTarget = '';
        $this->templateSaveFieldId = null;
        $this->templateSaveChanges = [];
    }

    /**
     * Confirm in the dialog: write what Save listed, close the card and say
     * how many people were told.
     */
    public function confirmTemplateSave(): void
    {
        $template = $this->authorizeTemplate('manage');
        $target = $this->templateSaveTarget;
        $fieldId = $this->templateSaveFieldId;
        $this->closeTemplateSaveModal();

        $saved = match ($target) {
            'beneficiaries' => $this->applyTemplateBeneficiaries($template),
            'files' => $this->applyTemplateFileTypes($template),
            'fillers' => $this->applyTemplateFillers($template),
            'field' => $this->applyTemplateField($template),
            'remove-field' => $fieldId !== null && $this->applyTemplateFieldRemoval($template, $fieldId),
            default => false,
        };

        if (! $saved) {
            return;
        }

        if (in_array($target, ['beneficiaries', 'files', 'fillers'], true)) {
            $this->editingTemplateSection = '';
        }

        unset($this->templateDraftMonths);

        $told = $target !== 'fillers' && $template->isConfirmed() ? count($this->templateNotifiables) : 0;

        Flux::toast(variant: 'success', text: $told > 0
            ? trans_choice('report_templates.save.saved_told', $told, ['count' => $told])
            : __('report_templates.save.saved'));
    }

    /**
     * @param  list<string>  $changes
     */
    private function openTemplateSaveModal(string $target, array $changes, ?int $fieldId = null): void
    {
        $this->templateSaveTarget = $target;
        $this->templateSaveFieldId = $fieldId;
        $this->templateSaveChanges = $changes;
        $this->showTemplateSaveModal = true;
    }

    /**
     * @return list<string>|null
     */
    private function beneficiaryChanges(ReportTemplate $template): ?array
    {
        $changes = [];

        if ($this->draftTracksPeopleReached !== $template->tracks_people_reached) {
            $changes[] = __($this->draftTracksPeopleReached ? 'report_templates.save.change_people_reached_on' : 'report_templates.save.change_people_reached_off');
        }

        if ($this->draftSplitsByAge !== $template->splits_by_age) {
            $changes[] = __($this->draftSplitsByAge ? 'report_templates.save.change_age_on' : 'report_templates.save.change_age_off');
        }

        try {
            $groups = SaveReportTemplateBeneficiarySettings::cleanGroups($this->draftAgeGroups);
        } catch (ValidationException $exception) {
            $this->addError('ageGroups', (string) collect($exception->errors())->flatten()->first());

            return null;
        }

        if ($this->draftSplitsByAge && $groups === []) {
            $this->addError('ageGroups', __('report_templates.age_groups.pick_one'));

            return null;
        }

        if ($groups !== $this->storedAgeGroups($template)) {
            $changes[] = __('report_templates.save.change_age_groups', ['groups' => implode(' · ', $groups)]);
        }

        return $changes;
    }

    /**
     * The kinds added and taken off, or null (with the error shown) when the
     * last kind was unticked.
     *
     * @return list<string>|null
     */
    private function fileTypeChanges(): ?array
    {
        $chosen = array_values(array_unique(array_map(intval(...), $this->draftFileTypeIds)));

        if ($chosen === []) {
            $this->addError('fileTypes', __('program_templates.show.supporting_files_keep_one'));

            return null;
        }

        $stored = $this->templateChosenFileTypeIds;
        $names = EvidenceType::query()->whereKey([...$chosen, ...$stored])->get()->mapWithKeys(fn (EvidenceType $type): array => [$type->id => $type->localizedName()]);
        $changes = [];

        foreach (array_diff($chosen, $stored) as $id) {
            $changes[] = __('report_templates.save.change_file_added', ['name' => $names[$id] ?? '']);
        }

        foreach (array_diff($stored, $chosen) as $id) {
            $changes[] = __('report_templates.save.change_file_removed', ['name' => $names[$id] ?? '']);
        }

        $settings = $this->templateFileTypeSettings;

        foreach (array_intersect($chosen, $stored) as $id) {
            $required = ($this->draftFileRequired[$id] ?? '1') !== '0';

            if ($required !== $settings[$id]['is_required']) {
                $changes[] = __($required ? 'report_templates.save.change_file_required' : 'report_templates.save.change_file_optional', ['name' => $names[$id] ?? '']);
            }

            if (trim((string) ($this->draftFileInstructions[$id] ?? '')) !== (string) $settings[$id]['instruction']) {
                $changes[] = __('report_templates.save.change_file_instruction', ['name' => $names[$id] ?? '']);
            }
        }

        foreach (array_diff($chosen, $stored) as $id) {
            if (($this->draftFileRequired[$id] ?? '1') === '0') {
                $changes[] = __('report_templates.save.change_file_optional', ['name' => $names[$id] ?? '']);
            }
        }

        return $changes;
    }

    /**
     * The People changes: the new main person, who joins or leaves each
     * list, and a new reviewer; or null (with the error shown) when no main
     * person is chosen or a reviewer is picked for a place with no center.
     *
     * @return list<string>|null
     */
    private function fillerChanges(ReportTemplate $template): ?array
    {
        $main = (int) $this->mainFillerId;

        if ($main <= 0) {
            $this->addError('mainFillerId', __('template_talk.fillers.main_required'));

            return null;
        }

        $reviewer = $this->templateReviewer;
        $storedReviewer = $reviewer['source'] === 'place' ? (int) $reviewer['userId'] : 0;
        $newReviewer = (int) $this->reviewerUserId;

        if ($newReviewer !== $storedReviewer && $template->place()->isUnset()) {
            $this->addError('reviewerUserId', __('template_talk.people.reviewer_place_unset'));

            return null;
        }

        $others = array_values(array_diff($this->pickedIds($this->otherFillerIds), [$main]));
        $commenters = $this->pickedIds($this->commenterIds);
        $readers = array_values(array_diff($this->pickedIds($this->readerIds), $commenters));
        $stored = $template->fillers()->get(['user_id', 'is_main']);
        $storedMain = (int) ($stored->firstWhere('is_main', true)->user_id ?? 0);
        $storedFillers = array_map(intval(...), $stored->pluck('user_id')->all());
        $watchers = $template->watchers()->get(['user_id', 'can_comment']);
        $storedReaders = array_map(intval(...), $watchers->where('can_comment', false)->pluck('user_id')->all());
        $storedCommenters = array_map(intval(...), $watchers->where('can_comment', true)->pluck('user_id')->all());
        $names = User::query()
            ->whereKey([$main, ...$others, ...$storedFillers, ...$readers, ...$storedReaders, ...$commenters, ...$storedCommenters, $newReviewer])
            ->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->name]);
        $changes = [];

        if ($main !== $storedMain) {
            $changes[] = __('report_templates.save.change_main', ['name' => $names[$main] ?? '']);
        }

        $lists = [
            ['added' => 'change_filler_added', 'removed' => 'change_filler_removed', 'now' => [$main, ...$others], 'was' => $storedFillers, 'shown' => $others],
            ['added' => 'change_reader_added', 'removed' => 'change_reader_removed', 'now' => $readers, 'was' => $storedReaders, 'shown' => $readers],
            ['added' => 'change_commenter_added', 'removed' => 'change_commenter_removed', 'now' => $commenters, 'was' => $storedCommenters, 'shown' => $commenters],
        ];

        foreach ($lists as $list) {
            foreach (array_diff($list['shown'], $list['was']) as $id) {
                $changes[] = __('report_templates.save.'.$list['added'], ['name' => $names[$id] ?? '']);
            }

            foreach (array_diff($list['was'], $list['now']) as $id) {
                $changes[] = __('report_templates.save.'.$list['removed'], ['name' => $names[$id] ?? '']);
            }
        }

        if ($newReviewer !== $storedReviewer) {
            $changes[] = $newReviewer === 0
                ? __('report_templates.save.change_reviewer_cleared')
                : __('report_templates.save.change_reviewer', ['name' => $names[$newReviewer] ?? '']);
        }

        return $changes;
    }

    /**
     * The template's age groups as stored, the standard ones when it has
     * none of its own.
     *
     * @return list<string>
     */
    private function storedAgeGroups(ReportTemplate $template): array
    {
        $groups = array_values(array_filter(array_map(strval(...), $template->age_groups ?? []), fn (string $group): bool => $group !== ''));

        return $groups === [] ? BeneficiaryLayout::DEFAULT_AGE_GROUPS : $groups;
    }

    private function discardTemplateDrafts(): void
    {
        $this->resetValidation();
        $this->resetTemplateFieldForm();
        $this->loadFillerForm();
        $this->draftAgeGroups = [];
        $this->newAgeGroup = '';
        $this->draftFileTypeIds = [];
        $this->draftFileRequired = [];
        $this->draftFileInstructions = [];
        $this->newFileKindEn = '';
        $this->newFileKindAr = '';
    }
}
