<?php

use App\Enums\ExtraFieldType;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFieldValue;
use App\Models\PlanIndicator;
use App\Models\ProgramTemplate;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateLine;
use App\Models\User;
use App\Support\MonthlyReportSupportingFiles;
use App\Support\Reporting\BeneficiaryLayout;
use App\Support\Reporting\QuarterEnds;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The template page's builder sections (Report Template Builder, Task 2.7):
| Beneficiaries reached, Extra fields and Supporting files, edited by the
| MEAL Manager only, read only for everyone else. Each save on a confirmed
| template sends report_template.changed once.
*/

beforeEach(fn () => $this->travelTo('2026-12-02 10:00:00'));

function tssTemplate(bool $confirmed = false): ReportTemplate
{
    return Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->when($confirmed, fn ($factory) => $factory->confirmed())->create());
}

/**
 * @param  array<string, string>  $query
 */
function tssPage(User $user, ReportTemplate $template, array $query = []): Testable
{
    return Livewire::actingAs($user)->withQueryParams($query)->test('pages::report-templates.show', ['reportTemplate' => $template]);
}

function tssOfficer(ReportTemplate $template): User
{
    holdMealManagerSlot();
    $officer = userWithRole('MEAL', insertHrEmployee());
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($template->city_id)->create(['employee_id' => $officer->employee_id]));

    return $officer;
}

function tssChanged(): int
{
    return Activity::query()->where('event', 'report_template.changed')->count();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function tssField(ReportTemplate $template, array $attributes = []): ReportTemplateField
{
    return Activity::withoutRecording(fn (): ReportTemplateField => ReportTemplateField::factory()->create(['report_template_id' => $template->id, ...$attributes]));
}

test('the sections appear as Beneficiaries reached, Narrative questions, Extra fields, Supporting files', function () {
    $template = tssTemplate();

    $html = tssPage(mealManager(), $template)->html();

    expect(strpos($html, 'data-section="beneficiaries"'))->toBeInt()
        ->and(strpos($html, 'data-section="beneficiaries"'))->toBeLessThan(strpos($html, 'data-section="questions"'))
        ->and(strpos($html, 'data-section="questions"'))->toBeLessThan(strpos($html, 'data-section="fields"'))
        ->and(strpos($html, 'data-section="fields"'))->toBeLessThan(strpos($html, 'data-section="files"'));
});

test('the MEAL Manager switches the people reached row and the age split in one confirmed save', function () {
    $template = tssTemplate(confirmed: true);
    $template->forceFill(['tracks_people_reached' => true, 'splits_by_age' => false])->save();

    $page = tssPage(mealManager(), $template)
        ->assertDontSeeHtml('data-test="template-beneficiaries-form"')
        ->call('editTemplateSection', 'beneficiaries')
        ->set('draftTracksPeopleReached', false)
        ->set('draftSplitsByAge', true)
        ->assertSee('0–5')
        ->call('askSaveTemplateSection')
        ->assertSet('showTemplateSaveModal', true)
        ->assertSee('The “People reached this month” row is taken off the table.')
        ->assertSee('Every row of the table is split by age group.');

    expect($template->fresh()->tracks_people_reached)->toBeTrue()
        ->and(tssChanged())->toBe(0);

    $page->call('confirmTemplateSave')
        ->assertSet('showTemplateSaveModal', false)
        ->assertSet('editingTemplateSection', '');

    expect($template->fresh()->tracks_people_reached)->toBeFalse()
        ->and($template->fresh()->splits_by_age)->toBeTrue()
        ->and(tssChanged())->toBe(1);
});

test('Cancel drops the ticks and a save that changes nothing asks nothing', function () {
    $template = tssTemplate(confirmed: true);

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->set('draftSplitsByAge', true)
        ->call('cancelTemplateSection')
        ->assertSet('editingTemplateSection', '')
        ->call('editTemplateSection', 'beneficiaries')
        ->call('askSaveTemplateSection')
        ->assertSet('showTemplateSaveModal', false)
        ->assertSet('editingTemplateSection', '');

    expect($template->fresh()->splits_by_age)->toBeFalse()->and(tssChanged())->toBe(0);
});

test('the dialog names the months of the reports still in draft', function () {
    $template = tssTemplate(confirmed: true);
    Activity::withoutRecording(function () use ($template): void {
        MonthlyReport::factory()->create(['report_template_id' => $template->id, 'period' => '2026-11-01']);
        MonthlyReport::factory()->submitted()->create(['report_template_id' => $template->id, 'period' => '2026-10-01']);
    });

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->set('draftSplitsByAge', true)
        ->call('askSaveTemplateSection')
        ->assertSee('Reports still in draft follow this change: Nov 2026.')
        ->assertSee('A draft that already has beneficiary numbers keeps its table.')
        ->assertDontSee('Oct 2026');
});

test('the age groups show as chips and name the program template', function () {
    $template = tssTemplate();
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create(['name' => 'Standard kids']));
    $template->forceFill(['splits_by_age' => true, 'program_template_id' => $programTemplate->id, 'age_groups' => ['1–4', '5+']])->save();

    tssPage(mealManager(), $template)
        ->assertSeeHtml('data-test="template-age-groups"')
        ->assertSeeInOrder(['1–4', '5+'])
        ->assertSee('Set in the program template “Standard kids”.')
        ->assertDontSee('The default age groups');
});

test('the MEAL Manager ticks standard age groups and adds his own, the table following', function () {
    $template = tssTemplate(confirmed: true);
    $template->forceFill(['splits_by_age' => true])->save();

    $page = tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->assertSet('draftAgeGroups', ['0–5', '6–12', '13–17', '18–24', '25–35', '36–59', '60+'])
        ->set('draftAgeGroups', ['6–12', '0–5'])
        ->set('newAgeGroup', '15–19')
        ->call('addAgeGroup')
        ->assertSet('draftAgeGroups', ['6–12', '0–5', '15–19'])
        ->assertSeeHtml('data-beneficiary-row="completed-2"')
        ->assertDontSeeHtml('data-beneficiary-row="completed-3"')
        ->call('askSaveTemplateSection')
        ->assertSee('Age groups: 0–5 · 6–12 · 15–19')
        ->call('confirmTemplateSave');

    expect($template->fresh()->age_groups)->toBe(['0–5', '6–12', '15–19'])
        ->and(tssChanged())->toBe(1);

    $page->call('editTemplateSection', 'beneficiaries')
        ->set('draftAgeGroups', [])
        ->call('askSaveTemplateSection')
        ->assertHasErrors('ageGroups')
        ->assertSet('showTemplateSaveModal', false);
});

test('the standard age groups ticked again are stored as the default', function () {
    $template = tssTemplate();
    $template->forceFill(['splits_by_age' => true, 'age_groups' => ['0–5', '15–19']])->save();

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->set('draftAgeGroups', ['0–5', '6–12', '13–17', '18–24', '25–35', '36–59', '60+'])
        ->call('askSaveTemplateSection')
        ->call('confirmTemplateSave');

    expect($template->fresh()->age_groups)->toBeNull();
});

test('without age groups of its own the template says the default groups apply', function () {
    $template = tssTemplate();
    $template->forceFill(['splits_by_age' => true])->save();

    tssPage(mealManager(), $template)->assertSee('0–5')->assertSee('The default age groups');
});

test('moving a field past the end changes nothing and sends no notice', function () {
    $template = tssTemplate(confirmed: true);
    $only = tssField($template);

    tssPage(mealManager(), $template)->call('moveTemplateField', $only->id, 'up');

    expect(tssChanged())->toBe(0);
});

test('the MEAL Manager adds, edits, moves and removes an extra field, each save confirmed', function () {
    $template = tssTemplate(confirmed: true);

    $page = tssPage(mealManager(), $template)
        ->assertDontSeeHtml('data-test="template-field-form"')
        ->call('editTemplateSection', 'fields')
        ->set('fieldLabelEn', 'Visits')
        ->set('fieldLabelAr', 'زيارات')
        ->set('fieldType', 'number')
        ->set('fieldFrequency', 'monthly')
        ->set('fieldRequired', true)
        ->call('askSaveTemplateField')
        ->assertSet('showTemplateSaveModal', true)
        ->assertSee('New field: Visits (Number, Monthly)');

    expect($template->fields()->count())->toBe(0);

    $page->call('confirmTemplateSave')->assertHasNoErrors();

    $visits = $template->fields()->current()->where('label_en', 'Visits')->sole();
    expect($visits->is_required)->toBeTrue()->and($visits->type->value)->toBe('number');

    $second = tssField($template, ['label_en' => 'Second', 'label_ar' => 'ثاني', 'sort_order' => 2]);
    $visits->forceFill(['sort_order' => 1])->save();

    $page->call('moveTemplateField', $second->id, 'up');
    expect($second->fresh()->sort_order)->toBe(1)->and($visits->fresh()->sort_order)->toBe(2);

    $page->call('editTemplateField', $visits->id)
        ->assertSet('fieldLabelEn', 'Visits')
        ->set('fieldLabelEn', 'Home visits')
        ->call('askSaveTemplateField')
        ->assertSee('Field changed: Home visits')
        ->call('confirmTemplateSave');
    expect($visits->fresh()->label_en)->toBe('Home visits');

    $page->call('askRemoveTemplateField', $visits->id)
        ->assertSee('Field removed: Home visits.');
    expect($visits->fresh()->removed_from)->toBeNull();

    $page->call('confirmTemplateSave');
    expect($visits->fresh()->removed_from)->not->toBeNull()
        ->and(tssChanged())->toBe(4);
});

test('saving a field without changing anything tells nobody', function () {
    $template = tssTemplate(confirmed: true);
    $field = tssField($template, ['label_en' => 'Visits', 'label_ar' => 'زيارات']);

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'fields')
        ->call('editTemplateField', $field->id)
        ->call('askSaveTemplateField')
        ->assertHasNoErrors()
        ->assertSet('showTemplateSaveModal', false);

    expect(tssChanged())->toBe(0);
});

test('every hidden radio of the field form sits inside its relative pill, so a press never scrolls the page away', function () {
    $html = tssPage(mealManager(), tssTemplate())
        ->call('editTemplateSection', 'fields')
        ->html();

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $hiddenRadios = (new DOMXPath($dom))->query('//form[@data-test="template-field-form"]//input[@type="radio" and contains(concat(" ", normalize-space(@class), " "), " sr-only ")]');
    $pillClasses = collect(iterator_to_array($hiddenRadios))
        ->map(fn (DOMElement $radio): array => $radio->parentNode instanceof DOMElement && $radio->parentNode->tagName === 'label' ? explode(' ', $radio->parentNode->getAttribute('class')) : []);

    expect($pillClasses)->toHaveCount(count(ExtraFieldType::cases()) + count(NarrativeQuestionFrequency::cases()))
        ->and($pillClasses->every(fn (array $classes): bool => in_array('relative', $classes, true)))->toBeTrue();
});

test('a choice field needs two choices and a bad field saves nothing', function () {
    $template = tssTemplate(confirmed: true);

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'fields')
        ->set('fieldLabelEn', 'Pick')
        ->set('fieldType', 'choice')
        ->set('fieldChoices', 'Only one')
        ->call('askSaveTemplateField')
        ->assertHasErrors('fieldChoices')
        ->assertSet('showTemplateSaveModal', false);

    expect($template->fields()->count())->toBe(0)->and(tssChanged())->toBe(0);
});

test('the MEAL Manager ticks and unticks required file kinds but never the last one', function () {
    $template = tssTemplate(confirmed: true);
    $photos = EvidenceType::factory()->create(['name_en' => 'Photos']);
    $sheet = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);
    $template->requiredFileTypes()->sync([$photos->id]);

    $page = tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'files')
        ->assertSet('draftFileTypeIds', [(string) $photos->id])
        ->set('draftFileTypeIds', [(string) $photos->id, (string) $sheet->id])
        ->call('askSaveTemplateSection')
        ->assertSee('Required from now on: Attendance sheet')
        ->call('confirmTemplateSave');
    expect($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toContain($photos->id, $sheet->id);

    $page->call('editTemplateSection', 'files')
        ->set('draftFileTypeIds', [(string) $sheet->id])
        ->call('askSaveTemplateSection')
        ->assertSee('No longer required: Photos')
        ->call('confirmTemplateSave');
    expect($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$sheet->id]);

    $page->call('editTemplateSection', 'files')
        ->set('draftFileTypeIds', [])
        ->call('askSaveTemplateSection')
        ->assertHasErrors('fileTypes')
        ->assertSet('showTemplateSaveModal', false);
    expect($template->requiredFileTypes()->count())->toBe(1)
        ->and(tssChanged())->toBe(2);
});

test('a switched off kind that was chosen is shown and can be unticked', function () {
    $template = tssTemplate();
    $old = EvidenceType::factory()->inactive()->create(['name_en' => 'Old register']);
    $photos = EvidenceType::factory()->create(['name_en' => 'Photos']);
    $template->requiredFileTypes()->sync([$old->id, $photos->id]);

    tssPage(mealManager(), $template)
        ->assertSee('Old register')
        ->assertSeeHtml('data-test="file-type-switched-off"')
        ->call('editTemplateSection', 'files')
        ->set('draftFileTypeIds', [(string) $photos->id])
        ->call('askSaveTemplateSection')
        ->call('confirmTemplateSave');

    expect($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$photos->id]);
});

test('a MEAL officer reads all three sections and is refused every action', function () {
    $template = tssTemplate(confirmed: true);
    $kind = EvidenceType::factory()->create();
    $template->requiredFileTypes()->sync([$kind->id]);
    $field = tssField($template);
    $officer = tssOfficer($template);

    tssPage($officer, $template)
        ->assertSeeHtml('data-section="beneficiaries"')
        ->assertSeeHtml('data-section="fields"')
        ->assertSeeHtml('data-section="files"')
        ->assertSee($field->label_en)
        ->assertDontSeeHtml('data-test="template-field-form"')
        ->assertDontSeeHtml('data-test="template-edit-beneficiaries"')
        ->assertDontSeeHtml('data-test="toggle-template-people-reached"');

    tssPage($officer, $template)->call('editTemplateSection', 'beneficiaries')->assertForbidden();
    tssPage($officer, $template)->set('draftSplitsByAge', true)->call('askSaveTemplateSection')->assertForbidden();
    tssPage($officer, $template)->call('confirmTemplateSave')->assertForbidden();
    tssPage($officer, $template)->set('fieldLabelEn', 'Nope')->call('askSaveTemplateField')->assertForbidden();
    tssPage($officer, $template)->call('editTemplateField', $field->id)->assertForbidden();
    tssPage($officer, $template)->call('moveTemplateField', $field->id, 'down')->assertForbidden();
    tssPage($officer, $template)->call('askRemoveTemplateField', $field->id)->assertForbidden();

    expect($template->fresh()->tracks_people_reached)->toBeTrue()
        ->and($template->fields()->current()->count())->toBe(1)
        ->and($template->requiredFileTypes()->count())->toBe(1)
        ->and(tssChanged())->toBe(0);
});

test('a template still pending says nobody is told and sends no change notice', function () {
    $template = tssTemplate();

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->set('draftSplitsByAge', true)
        ->call('askSaveTemplateSection')
        ->assertSee('Nobody is told yet: the template is not confirmed.')
        ->call('confirmTemplateSave');

    expect($template->fresh()->splits_by_age)->toBeTrue()->and(tssChanged())->toBe(0);
});

test('the line editor no longer shows or edits required evidence', function () {
    $template = tssTemplate(confirmed: true);
    $kind = EvidenceType::factory()->create(['name_en' => 'Receipts']);
    $line = Activity::withoutRecording(function () use ($template, $kind): ReportTemplateLine {
        $indicator = Indicator::factory()->create(['library_indicator_id' => LibraryIndicator::factory()->create()->id]);
        $target = PlanIndicator::factory()->forProposal($template->proposals()->firstOrFail())->create(['indicator_id' => $indicator->id]);
        $line = ReportTemplateLine::factory()->confirmed()->create(['report_template_id' => $template->id, 'plan_indicator_id' => $target->id, 'effective_from' => '2026-11-01']);
        $line->evidenceTypes()->sync([$kind->id]);

        return $line;
    });

    tssPage(mealManager(), $template)
        ->assertDontSee('Required evidence')
        ->call('openTemplateLineModal', $line->id)
        ->assertDontSeeHtml('data-test="template-line-evidence"')
        ->set('templateLineSchedule', 'selected_months')
        ->set('templateLineMonths', ['3'])
        ->call('saveTemplateLine');

    expect($line->fresh()->schedule_months)->toEqual([3])
        ->and($line->evidenceTypes()->count())->toBe(1);
});

test('the preview shows the beneficiaries table, the extra fields and the supporting files', function () {
    $template = tssTemplate(confirmed: true);
    $template->forceFill(['splits_by_age' => true])->save();
    $kind = EvidenceType::factory()->create(['name_en' => 'Photos']);
    $template->requiredFileTypes()->sync([$kind->id]);
    tssField($template, ['label_en' => 'Monthly visits', 'label_ar' => 'زيارات شهرية']);
    tssField($template, ['label_en' => 'Quarter review', 'label_ar' => 'مراجعة', 'frequency' => 'quarter_end']);

    $month = QuarterEnds::startOf($template->proposals()->firstOrFail())->addMonths(2);
    $quarterEnd = QuarterEnds::proposalsEndingIn($template, $month);
    $page = tssPage(mealManager(), $template, ['tab' => 'preview', 'month' => $month->format('Y-m')]);
    $html = $page->html();
    $blockStart = strpos($html, 'data-test="preview-quarter"');

    expect($quarterEnd)->not->toBeEmpty()
        ->and($blockStart)->toBeInt()
        ->and(strpos($html, 'Quarter review', $blockStart))->toBeInt()
        ->and(strpos($html, 'Quarter review', $blockStart))->toBeLessThan(strpos($html, 'data-test="preview-beneficiaries"'));

    tssPage(mealManager(), $template, ['tab' => 'preview'])
        ->assertSeeHtml('data-test="preview-beneficiaries"')
        ->assertSeeHtml('data-beneficiaries-table')
        ->assertSeeHtml('data-test="preview-fields"')
        ->assertSee('Monthly visits')
        ->assertSeeHtml('data-test="preview-files"')
        ->assertSee('Photos');
});

test('the calendar has a beneficiaries row and a monthly extra fields row', function () {
    $template = tssTemplate(confirmed: true);
    tssField($template, ['label_en' => 'Monthly visits']);

    tssPage(mealManager(), $template, ['tab' => 'calendar'])
        ->assertSeeHtml('data-cal-beneficiaries')
        ->assertSeeHtml('data-cal-fields');
});

test('a template with no monthly extra field has no extra fields row on the calendar', function () {
    $template = tssTemplate(confirmed: true);

    tssPage(mealManager(), $template, ['tab' => 'calendar'])
        ->assertSeeHtml('data-cal-beneficiaries')
        ->assertDontSeeHtml('data-cal-fields');
});

test('the new calendar rows use their own marks, labels and legend', function () {
    $template = tssTemplate(confirmed: true);
    tssField($template, ['label_en' => 'Monthly visits']);

    $page = tssPage(mealManager(), $template, ['tab' => 'calendar'])
        ->assertSeeHtml('data-cal-mark="table"')
        ->assertSeeHtml('data-cal-mark="field"')
        ->assertSeeHtml('aria-label="Beneficiaries table and supporting files, due every month."')
        ->assertSeeHtml('aria-label="Monthly extra field asked that month."')
        ->assertSee('Beneficiaries table and supporting files, due every month.')
        ->assertSee('Monthly extra field asked that month.');

    $html = $page->html();
    $row = substr($html, strpos($html, 'data-cal-beneficiaries'));
    $row = substr($row, 0, strpos($row, '</tr>'));

    expect($row)->not->toContain('data-cal-mark="due"')->and($row)->not->toContain('data-cal-mark="question"');
});

test('a kind can be made optional with a note, and a new kind is added and ticked', function () {
    $template = tssTemplate(confirmed: true);
    $sheet = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);
    $template->requiredFileTypes()->sync([$sheet->id]);

    $page = tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'files')
        ->assertSet('draftFileRequired', [$sheet->id => '1'])
        ->set('newFileKindAr', 'صور الجلسة')
        ->set('newFileKindEn', 'Session photos')
        ->call('addTemplateFileKind')
        ->assertHasNoErrors();

    $photos = EvidenceType::query()->where('name_en', 'Session photos')->sole();

    $page->assertSet('draftFileTypeIds', [(string) $sheet->id, (string) $photos->id])
        ->set("draftFileRequired.{$photos->id}", '0')
        ->set("draftFileInstructions.{$sheet->id}", 'Signed by the trainer')
        ->call('askSaveTemplateSection')
        ->assertSee('Required from now on: Session photos')
        ->assertSee('Optional from now on: Session photos')
        ->assertSee('New note for the center: Attendance sheet')
        ->call('confirmTemplateSave');

    $stored = $template->requiredFileTypes()->get()->mapWithKeys(fn (EvidenceType $type): array => [$type->id => [(bool) $type->pivot->is_required, $type->pivot->instruction]])->all();

    expect($stored)->toBe([$sheet->id => [true, 'Signed by the trainer'], $photos->id => [false, null]])
        ->and(tssChanged())->toBe(1);
});

test('an optional kind is offered but never owed by the report', function () {
    $template = tssTemplate(confirmed: true);
    $sheet = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);
    $photos = EvidenceType::factory()->create(['name_en' => 'Photos']);
    $template->requiredFileTypes()->sync([$sheet->id => ['is_required' => true], $photos->id => ['is_required' => false, 'instruction' => 'Only if there was an event']]);
    $report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $template->id]));

    $status = MonthlyReportSupportingFiles::status($report->fresh(), collect());

    expect($status['asked']->modelKeys())->toBe([$sheet->id, $photos->id])
        ->and($status['missing']->modelKeys())->toBe([$sheet->id]);
});

test('a percentage line shows its denominator on its card, and an alert when it has none', function () {
    $template = tssTemplate();
    $percentageLine = fn (?string $basis, ?int $fixedDenominator, ?string $denominatorLabel = null): ReportTemplateLine => Activity::withoutRecording(function () use ($template, $basis, $fixedDenominator, $denominatorLabel): ReportTemplateLine {
        $library = LibraryIndicator::factory()->create(['measure' => 'percentage', 'denominator_basis' => $basis, 'denominator_label' => $denominatorLabel]);
        $target = PlanIndicator::factory()->create(['indicator_id' => Indicator::factory()->create(['library_indicator_id' => $library->id])->id]);

        return ReportTemplateLine::factory()->create(['report_template_id' => $template->id, 'plan_indicator_id' => $target->id, 'fixed_denominator' => $fixedDenominator]);
    });
    $fixed = $percentageLine('fixed', 120);
    $percentageLine('entered', null, 'Trained people');
    $noBasis = $percentageLine(null, null);

    tssPage(mealManager(), $template)
        ->assertSeeHtml('data-template-denominator="'.$fixed->id.'"')
        ->assertSee(__('report_templates.tab.denominator_fixed', ['count' => '120']))
        ->assertSee(__('report_templates.tab.denominator_entered_named', ['label' => 'Trained people']))
        ->assertSeeHtml('data-template-flag="denominator-basis-'.$noBasis->id.'"')
        ->assertDontSeeHtml('data-template-flag="denominator-basis-'.$fixed->id.'"');
});

test('an age group typed with a hyphen or spaced dash is the standard group, not a second copy', function () {
    $template = tssTemplate(confirmed: true);
    $template->forceFill(['splits_by_age' => true])->save();

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->set('newAgeGroup', '0-5')
        ->call('addAgeGroup')
        ->set('newAgeGroup', '13 — 17')
        ->call('addAgeGroup')
        ->assertSet('draftAgeGroups', BeneficiaryLayout::DEFAULT_AGE_GROUPS)
        ->set('draftAgeGroups', ['0-5', '15 - 19'])
        ->call('askSaveTemplateSection')
        ->call('confirmTemplateSave')
        ->assertHasNoErrors();

    expect($template->fresh()->age_groups)->toBe(['0–5', '15–19']);
});

test('the field dialog never opens for a type or timing change a field with values refuses', function () {
    $template = tssTemplate(confirmed: true);
    $field = tssField($template, ['type' => 'number']);
    $report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $template->id]));
    Activity::withoutRecording(fn () => MonthlyReportFieldValue::factory()->create(['monthly_report_id' => $report->id, 'report_template_field_id' => $field->id, 'value' => '4']));

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'fields')
        ->call('editTemplateField', $field->id)
        ->set('fieldType', 'short_text')
        ->call('askSaveTemplateField')
        ->assertHasErrors(['fieldType' => __('extra_fields.locked')])
        ->assertSet('showTemplateSaveModal', false);

    expect($field->fresh()->type->value)->toBe('number');
});

test('a field edited in another tab meanwhile is not overwritten, even within the same second', function () {
    $template = tssTemplate(confirmed: true);
    $field = tssField($template, ['label_en' => 'Visits', 'is_required' => false]);
    $manager = mealManager();

    $first = tssPage($manager, $template)->call('editTemplateSection', 'fields')->call('editTemplateField', $field->id);

    tssPage($manager, $template)->call('editTemplateSection', 'fields')->call('editTemplateField', $field->id)
        ->set('fieldLabelEn', 'Home visits')
        ->call('askSaveTemplateField')
        ->call('confirmTemplateSave');

    $first->set('fieldRequired', true)
        ->call('askSaveTemplateField')
        ->assertSet('showTemplateSaveModal', false)
        ->assertSet('editingTemplateFieldId', null);

    expect($field->fresh()->label_en)->toBe('Home visits')
        ->and($field->fresh()->is_required)->toBeFalse();
});

test('a switched off kind is neither counted nor previewed as required, as Send does not owe it', function () {
    $template = tssTemplate(confirmed: true);
    [$active, $off] = Activity::withoutRecording(fn (): array => [
        EvidenceType::factory()->create(['name_en' => 'Attendance sheet']),
        EvidenceType::factory()->create(['name_en' => 'Old photo kind']),
    ]);
    $template->requiredFileTypes()->sync([$active->id => ['is_required' => true], $off->id => ['is_required' => true]]);
    $off->forceFill(['is_active' => false])->save();

    $page = tssPage(mealManager(), $template)->assertSee(trans_choice('report_templates.files.summary', 2, ['count' => 2, 'required' => 1]));
    $page->call('setTemplateTab', 'preview')->set('previewMonth', '2026-12');

    expect(collect($page->get('monthPreview')['files'])->pluck('name')->all())->toBe(['Attendance sheet']);
});

test('whole-array sets of the files card and the age groups save (Livewire may send the parent array)', function () {
    $template = tssTemplate(confirmed: true);
    [$photo, $list] = Activity::withoutRecording(fn (): array => [EvidenceType::factory()->create(), EvidenceType::factory()->create()]);

    $page = tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'files')
        ->set('draftFileTypeIds', [(string) $photo->id, (string) $list->id])
        ->set('draftFileRequired', [$photo->id => '1', $list->id => '0'])
        ->set('draftFileInstructions', [$photo->id => 'Front of the center', $list->id => ''])
        ->call('askSaveTemplateSection')
        ->assertSet('showTemplateSaveModal', true)
        ->call('confirmTemplateSave')
        ->assertHasNoErrors();

    expect($template->fresh()->fileKindSettings())->toBe([
        $photo->id => ['is_required' => true, 'instruction' => 'Front of the center'],
        $list->id => ['is_required' => false, 'instruction' => null],
    ]);

    $page->call('editTemplateSection', 'beneficiaries')
        ->set('draftSplitsByAge', true)
        ->set('draftAgeGroups', ['0–5', '60+', '15–19'])
        ->call('askSaveTemplateSection')
        ->call('confirmTemplateSave')
        ->assertHasNoErrors();

    expect($template->fresh()->age_groups)->toBe(['0–5', '60+', '15–19']);
});

test('a draft that already saved beneficiary numbers keeps its table when the template changes', function () {
    $template = tssTemplate(confirmed: true);
    $draft = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $template->id, 'period' => '2026-12-01', 'beneficiary_layout' => ['people_reached' => true, 'age_groups' => null]]));

    tssPage(mealManager(), $template)
        ->call('editTemplateSection', 'beneficiaries')
        ->set('draftTracksPeopleReached', false)
        ->set('draftSplitsByAge', true)
        ->call('askSaveTemplateSection')
        ->call('confirmTemplateSave');

    expect(BeneficiaryLayout::forReport($draft->fresh()))->toBe(['people_reached' => true, 'age_groups' => null])
        ->and(BeneficiaryLayout::forTemplate($template->fresh())['people_reached'])->toBeFalse();
});
