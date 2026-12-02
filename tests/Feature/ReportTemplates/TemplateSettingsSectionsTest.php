<?php

use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\PlanIndicator;
use App\Models\ProgramTemplate;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateLine;
use App\Models\User;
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

test('the MEAL Manager switches the people reached row and the age split', function () {
    $template = tssTemplate(confirmed: true);
    $template->forceFill(['tracks_people_reached' => true, 'splits_by_age' => false])->save();

    tssPage(mealManager(), $template)
        ->call('toggleTemplatePeopleReached')
        ->call('toggleTemplateSplitsByAge');

    expect($template->fresh()->tracks_people_reached)->toBeFalse()
        ->and($template->fresh()->splits_by_age)->toBeTrue()
        ->and(tssChanged())->toBe(2);
});

test('the age groups are read only here and name the program template', function () {
    $template = tssTemplate();
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create(['name' => 'Standard kids']));
    $template->forceFill(['splits_by_age' => true, 'program_template_id' => $programTemplate->id, 'age_groups' => ['1–4', '5+']])->save();

    tssPage(mealManager(), $template)
        ->assertSeeHtml('data-test="template-age-groups"')
        ->assertSee('1–4 · 5+')
        ->assertSee('Set in the program template “Standard kids”.')
        ->assertDontSee('The default age groups');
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

test('the MEAL Manager adds, edits, moves and removes an extra field', function () {
    $template = tssTemplate(confirmed: true);

    $page = tssPage(mealManager(), $template)
        ->set('fieldLabelEn', 'Visits')
        ->set('fieldLabelAr', 'زيارات')
        ->set('fieldType', 'number')
        ->set('fieldFrequency', 'monthly')
        ->set('fieldRequired', true)
        ->call('saveTemplateField')
        ->assertHasNoErrors();

    $visits = $template->fields()->current()->where('label_en', 'Visits')->sole();
    expect($visits->is_required)->toBeTrue()->and($visits->type->value)->toBe('number');

    $second = tssField($template, ['label_en' => 'Second', 'label_ar' => 'ثاني', 'sort_order' => 2]);
    $visits->forceFill(['sort_order' => 1])->save();

    $page->call('moveTemplateField', $second->id, 'up');
    expect($second->fresh()->sort_order)->toBe(1)->and($visits->fresh()->sort_order)->toBe(2);

    $page->call('editTemplateField', $visits->id)
        ->assertSet('fieldLabelEn', 'Visits')
        ->set('fieldLabelEn', 'Home visits')
        ->call('saveTemplateField');
    expect($visits->fresh()->label_en)->toBe('Home visits');

    $page->call('removeTemplateField', $visits->id);
    expect($visits->fresh()->removed_from)->not->toBeNull()
        ->and(tssChanged())->toBe(4);
});

test('saving a field without changing anything tells nobody', function () {
    $template = tssTemplate(confirmed: true);
    $field = tssField($template, ['label_en' => 'Visits', 'label_ar' => 'زيارات']);

    tssPage(mealManager(), $template)
        ->call('editTemplateField', $field->id)
        ->call('saveTemplateField')
        ->assertHasNoErrors();

    expect(tssChanged())->toBe(0);
});

test('a choice field needs two choices and a bad field saves nothing', function () {
    $template = tssTemplate(confirmed: true);

    tssPage(mealManager(), $template)
        ->set('fieldLabelEn', 'Pick')
        ->set('fieldType', 'choice')
        ->set('fieldChoices', 'Only one')
        ->call('saveTemplateField')
        ->assertHasErrors('fieldChoices');

    expect($template->fields()->count())->toBe(0)->and(tssChanged())->toBe(0);
});

test('the MEAL Manager ticks and unticks required file kinds but never the last one', function () {
    $template = tssTemplate(confirmed: true);
    $photos = EvidenceType::factory()->create(['name_en' => 'Photos']);
    $sheet = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);
    $template->requiredFileTypes()->sync([$photos->id]);

    $page = tssPage(mealManager(), $template)->call('toggleTemplateFileType', $sheet->id);
    expect($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toContain($photos->id, $sheet->id);

    $page->call('toggleTemplateFileType', $photos->id);
    expect($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$sheet->id]);

    $page->call('toggleTemplateFileType', $sheet->id)->assertHasErrors('fileTypes');
    expect($template->requiredFileTypes()->count())->toBe(1)
        ->and(tssChanged())->toBe(2);
});

test('a refused untick of the last kind renders a new ticked checkbox', function () {
    $template = tssTemplate();
    $sheet = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);
    $template->requiredFileTypes()->sync([$sheet->id]);
    $keyOf = function (string $html) use ($sheet): string {
        preg_match('/wire:key="(template-file-type-'.$sheet->id.'[^"]*)"/', $html, $match);

        return $match[1] ?? '';
    };

    $page = tssPage(mealManager(), $template);
    $before = $keyOf($page->html());

    $page->call('toggleTemplateFileType', $sheet->id)->assertHasErrors('fileTypes');

    expect($before)->not->toBe('')
        ->and($keyOf($page->html()))->not->toBe($before)
        ->and($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$sheet->id]);
});

test('a switched off kind that was chosen is shown and can be unticked', function () {
    $template = tssTemplate();
    $old = EvidenceType::factory()->inactive()->create(['name_en' => 'Old register']);
    $photos = EvidenceType::factory()->create(['name_en' => 'Photos']);
    $template->requiredFileTypes()->sync([$old->id, $photos->id]);

    $page = tssPage(mealManager(), $template)->assertSee('Old register')->assertSeeHtml('data-test="file-type-switched-off"');
    $page->call('toggleTemplateFileType', $old->id);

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
        ->assertDontSeeHtml('data-test="toggle-template-people-reached"');

    tssPage($officer, $template)->call('toggleTemplatePeopleReached')->assertForbidden();
    tssPage($officer, $template)->call('toggleTemplateSplitsByAge')->assertForbidden();
    tssPage($officer, $template)->set('fieldLabelEn', 'Nope')->call('saveTemplateField')->assertForbidden();
    tssPage($officer, $template)->call('editTemplateField', $field->id)->assertForbidden();
    tssPage($officer, $template)->call('moveTemplateField', $field->id, 'down')->assertForbidden();
    tssPage($officer, $template)->call('removeTemplateField', $field->id)->assertForbidden();
    tssPage($officer, $template)->call('toggleTemplateFileType', $kind->id)->assertForbidden();

    expect($template->fresh()->tracks_people_reached)->toBeTrue()
        ->and($template->fields()->current()->count())->toBe(1)
        ->and($template->requiredFileTypes()->count())->toBe(1)
        ->and(tssChanged())->toBe(0);
});

test('a template still pending sends no change notice for these edits', function () {
    $template = tssTemplate();

    tssPage(mealManager(), $template)->call('toggleTemplateSplitsByAge');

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
