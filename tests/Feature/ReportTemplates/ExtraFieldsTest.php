<?php

use App\Actions\MonthlyReports\SaveMonthlyReportBeneficiaries;
use App\Actions\MonthlyReports\SaveMonthlyReportFieldValues;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\ProgramTemplates\ApplyProgramTemplate;
use App\Actions\ProgramTemplates\RemoveProgramTemplateField;
use App\Actions\ProgramTemplates\SaveProgramTemplateField;
use App\Actions\ReportTemplates\MoveReportTemplateField;
use App\Actions\ReportTemplates\RemoveReportTemplateField;
use App\Actions\ReportTemplates\SaveReportTemplateField;
use App\Actions\ReportTemplates\StartReportTemplate;
use App\Enums\ExtraFieldType;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFieldValue;
use App\Models\Program;
use App\Models\ProgramTemplate;
use App\Models\ProgramTemplateField;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Support\Reporting\PlaceBridge;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| Extra fields (Report Template Builder, Task 2.2): the MEAL Manager adds
| fields to a report template or to a program template; the preparer fills
| them in the draft report; a required one blocks submit; a removed one
| leaves drafts only; a quarter-end field is asked once per proposal whose
| quarter ends that month.
*/

beforeEach(function () {
    $this->travelTo('2027-01-05 10:00:00');
    $city = insertHrCity('Aleppo');
    $ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $ownerEmployee);
    $officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($city)->create(['employee_id' => $officerEmployee]));
    $this->officer = userWithRole('MEAL', $officerEmployee);

    $row = placeRowFrom([
        'program_id' => Program::factory()->create()->id,
        'city_id' => $city,
        'center_id' => null,
        'user_id' => $ownerEmployee,
        'start_date' => '2026-01-01',
        'end_date' => '2027-12-31',
    ], 'active');
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($row->place(), $row->proposal)->create());
    $this->january = $this->template->proposals()->sole();
    $this->january->forceFill(['name' => 'January proposal', 'planned_date_begin' => '2026-01-10', 'actual_date_begin' => null])->save();
    $this->november = Proposal::factory()->create(['name' => 'November proposal', 'planned_date_begin' => '2026-11-03']);
    $this->template->proposals()->attach($this->november->id, ['joined_at' => now()]);
});

function fieldReport(string $month = '2026-12-01', MonthlyReportStatus $status = MonthlyReportStatus::Draft): MonthlyReport
{
    $attributes = ['report_template_id' => test()->template->id, 'period' => $month];

    $existing = MonthlyReport::query()->where($attributes)->first();

    if ($existing !== null) {
        return $existing;
    }

    return Activity::withoutRecording(fn (): MonthlyReport => $status === MonthlyReportStatus::Draft
        ? MonthlyReport::factory()->create($attributes)
        : MonthlyReport::factory()->submitted()->create([...$attributes, 'prepared_by' => test()->owner->id, 'submitted_by' => test()->owner->id]));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fieldInput(array $overrides = []): array
{
    return [
        'label_en' => 'Volunteers this month', 'label_ar' => 'المتطوعون هذا الشهر',
        'type' => 'number', 'frequency' => 'monthly', 'is_required' => false, ...$overrides,
    ];
}

it('lets the MEAL Manager add a choice field with at least two choices', function () {
    $this->actingAs(mealManager());

    $field = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput([
        'label_en' => 'Was the venue safe?', 'type' => 'choice', 'options' => ['Yes, fully', '  Partly ', ''], 'is_required' => true,
    ]));

    expect($field->type)->toBe(ExtraFieldType::Choice)
        ->and($field->options)->toBe(['Yes, fully', 'Partly'])
        ->and($field->is_required)->toBeTrue()
        ->and($field->sort_order)->toBe(1)
        ->and($this->template->fields()->count())->toBe(1);
});

it('refuses a choice field with fewer than two choices', function () {
    $this->actingAs(mealManager());

    expect(fn () => app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['type' => 'choice', 'options' => ['Only one']])))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['options'][0])->toBe(__('extra_fields.choices_needed')));

    expect(__('extra_fields.choices_needed'))->toBe('Give at least two choices.')
        ->and(ReportTemplateField::query()->count())->toBe(0);
    app()->setLocale('ar');
    expect(__('extra_fields.choices_needed'))->toBe('أدخل خيارين على الأقل.');
});

it('requires a label and a known type', function () {
    $this->actingAs(mealManager());

    expect(fn () => app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['label_en' => '', 'label_ar' => ''])))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['label_ar'][0])->toBe('Write the field’s label.'));
    expect(fn () => app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['type' => 'colour'])))
        ->toThrow(ValidationException::class);
});

it('refuses anyone but the MEAL Manager and writes nothing', function (string $who) {
    $this->actingAs($who === 'officer' ? $this->officer : $this->owner);

    expect(fn () => app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput()))->toThrow(AuthorizationException::class);
    expect(ReportTemplateField::query()->count())->toBe(0);
})->with(['officer', 'owner']);

it('edits a field and moves it up and down within its frequency', function () {
    $this->actingAs(mealManager());
    $first = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['label_en' => 'A']));
    $second = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['label_en' => 'B']));
    $quarter = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['label_en' => 'Q', 'frequency' => 'quarter_end']));

    app(SaveReportTemplateField::class)->handle($this->template, $first->id, fieldInput(['label_en' => 'A2']));
    $moved = app(MoveReportTemplateField::class)->handle($this->template, $second->id, 'up');
    $pastEnd = app(MoveReportTemplateField::class)->handle($this->template, $quarter->id, 'down');

    expect($moved)->toBeTrue()->and($pastEnd)->toBeFalse()
        ->and($this->template->fields()->pluck('label_en')->all())->toBe(['B', 'A2', 'Q']);
});

it('deletes a field of a pending template but only marks it removed on a confirmed one', function () {
    $this->actingAs(mealManager());
    $confirmed = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput());
    app(RemoveReportTemplateField::class)->handle($this->template, $confirmed->id);

    expect($confirmed->fresh()->removed_from->toDateString())->toBe('2027-01-01');

    $pending = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create());
    $field = app(SaveReportTemplateField::class)->handle($pending, null, fieldInput());
    app(RemoveReportTemplateField::class)->handle($pending, $field->id);

    expect(ReportTemplateField::query()->whereKey($field->id)->exists())->toBeFalse();
});

it('saves the values of a draft and validates them by type', function () {
    $number = ReportTemplateField::factory()->number()->create(['report_template_id' => $this->template->id]);
    $report = fieldReport();
    $this->actingAs($this->owner);

    app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $number->id, 'value' => '42']]);
    app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $number->id, 'value' => '43']]);

    expect(MonthlyReportFieldValue::query()->sole()->only(['value', 'label']))->toBe(['value' => '43', 'label' => $number->label_ar]);
    expect(fn () => app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $number->id, 'value' => 'many']]))
        ->toThrow(ValidationException::class);
});

it('validates choice and yes/no values against what the field allows', function () {
    $choice = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id, 'type' => ExtraFieldType::Choice, 'options' => ['A', 'B']]);
    $yesNo = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id, 'type' => ExtraFieldType::YesNo]);
    $report = fieldReport();
    $this->actingAs($this->owner);

    app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $choice->id, 'value' => 'B'], ['field_id' => $yesNo->id, 'value' => 'yes']]);

    expect(fn () => app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $choice->id, 'value' => 'C']]))->toThrow(ValidationException::class);
    expect(fn () => app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $yesNo->id, 'value' => 'maybe']]))->toThrow(ValidationException::class);
});

it('does not write values to a submitted report or for a viewer who cannot update', function () {
    $field = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id]);
    $submitted = fieldReport(status: MonthlyReportStatus::Submitted);
    $this->actingAs($this->owner);

    expect(fn () => app(SaveMonthlyReportFieldValues::class)->handle($submitted, MonthlyReportStatus::Submitted, [['field_id' => $field->id, 'value' => 'x']]))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(SaveMonthlyReportFieldValues::class)->handle($submitted, MonthlyReportStatus::Draft, [['field_id' => $field->id, 'value' => 'x']]))
        ->toThrow(ValidationException::class);
    expect(MonthlyReportFieldValue::query()->count())->toBe(0);
});

it('blocks submit while a required field is empty', function () {
    $required = ReportTemplateField::factory()->required()->create(['report_template_id' => $this->template->id]);
    $optional = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id]);
    $report = fieldReport('2026-11-01');
    $this->actingAs($this->owner);
    app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 0],
        ['kind' => 'reached', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]);

    expect(fn () => app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('fields'));

    app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $required->id, 'value' => 'filled']]);

    SaveMonthlyReportFieldValues::ensureRequiredFilled($report->fresh());

    try {
        app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);
    } catch (ValidationException $exception) {
        expect($exception->errors())->not->toHaveKey('fields');
    }

    expect($optional->exists)->toBeTrue();
});

it('drops a removed field from drafts and keeps what a submitted report stored', function () {
    $field = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id]);
    $submitted = fieldReport('2026-11-01', MonthlyReportStatus::Submitted);
    MonthlyReportFieldValue::factory()->create(['monthly_report_id' => $submitted->id, 'report_template_field_id' => $field->id, 'label' => $field->label_ar, 'value' => 'kept']);
    $this->actingAs(mealManager());
    app(RemoveReportTemplateField::class)->handle($this->template, $field->id);

    expect(SaveMonthlyReportFieldValues::slots(fieldReport('2026-12-01')))->toHaveCount(0)
        ->and(SaveMonthlyReportFieldValues::slots(fieldReport('2027-02-01')))->toHaveCount(0)
        ->and(MonthlyReportFieldValue::query()->where('monthly_report_id', $submitted->id)->sole()->value)->toBe('kept');
});

it('asks a quarter-end field once for each proposal whose quarter ends that month', function () {
    $monthly = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id]);
    $quarterly = ReportTemplateField::factory()->quarterEnd()->create(['report_template_id' => $this->template->id]);
    $slots = fn (string $month): array => SaveMonthlyReportFieldValues::slots(fieldReport($month))->map(fn (array $slot): array => [$slot['field']->id, $slot['proposal']?->id])->values()->all();

    expect($slots('2026-12-01'))->toBe([[$monthly->id, null], [$quarterly->id, $this->january->id]])
        ->and($slots('2027-01-01'))->toBe([[$monthly->id, null], [$quarterly->id, $this->november->id]])
        ->and($slots('2026-11-01'))->toBe([[$monthly->id, null]]);

    $this->actingAs($this->owner);
    $report = fieldReport('2026-12-01');
    app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $quarterly->id, 'proposal_id' => $this->january->id, 'value' => 'Q1']]);

    expect(fn () => app(SaveMonthlyReportFieldValues::class)->handle($report, MonthlyReportStatus::Draft, [['field_id' => $quarterly->id, 'proposal_id' => $this->november->id, 'value' => 'no']]))
        ->toThrow(ModelNotFoundException::class);
});

it('counts a blank required field in the progress until it is filled', function () {
    $required = ReportTemplateField::factory()->number()->required()->create(['report_template_id' => $this->template->id]);
    ReportTemplateField::factory()->number()->create(['report_template_id' => $this->template->id]);
    $report = fieldReport('2026-11-01');
    $needed = trans_choice('monthly_reports.needed_fields', 1, ['count' => 1]);

    $page = Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report]);

    expect($page->instance()->progress['needed'])->toContain($needed);
    $done = $page->instance()->progress['done'];

    $page->set('fieldValues.'.$required->id, '4')->assertHasNoErrors();

    expect($page->instance()->progress['needed'])->not->toContain($needed)
        ->and($page->instance()->progress['done'])->toBe($done + 1);
});

it('fills a field from the report page and shows it read only after submit', function () {
    $field = ReportTemplateField::factory()->number()->create(['report_template_id' => $this->template->id, 'label_en' => 'Volunteers this month']);
    $report = fieldReport();

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->assertSee('Volunteers this month')
        ->set('fieldValues.'.$field->id, '7')
        ->assertHasNoErrors();

    expect(MonthlyReportFieldValue::query()->sole()->value)->toBe('7');

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->set('fieldValues.'.$field->id, 'many')
        ->assertHasErrors('fieldValues.'.$field->id);
});

it('lets the MEAL Manager add and remove a field of a program template', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $this->actingAs(mealManager());

    $field = app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput());

    expect($programTemplate->fresh()->has_unapplied_changes)->toBeTrue()
        ->and($programTemplate->fields()->count())->toBe(1);

    $programTemplate->forceFill(['has_unapplied_changes' => false])->save();
    app(RemoveProgramTemplateField::class)->handle($programTemplate, $field->id);

    expect($programTemplate->fresh()->has_unapplied_changes)->toBeTrue()
        ->and(ProgramTemplateField::query()->count())->toBe(0);

    $this->actingAs($this->officer);
    expect(fn () => app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput()))->toThrow(AuthorizationException::class);
});

it('carries program template fields to running report templates by source field, and switches dropped ones off', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $running = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->create(['program_id' => $programTemplate->program_id, 'program_template_id' => $programTemplate->id]));
    $this->actingAs(mealManager());

    $kept = app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput(['label_en' => 'Kept']));
    $dropped = app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput(['label_en' => 'Dropped']));
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);

    expect($running->fields()->pluck('label_en')->all())->toBe(['Kept', 'Dropped'])
        ->and($running->fields()->pluck('source_field_id')->all())->toBe([$kept->id, $dropped->id]);

    app(RemoveProgramTemplateField::class)->handle($programTemplate->fresh(), $dropped->id);
    $added = app(SaveProgramTemplateField::class)->handle($programTemplate->fresh(), null, fieldInput(['label_en' => 'Added']));
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);

    $fields = $running->fields()->get()->keyBy('label_en');

    expect($fields['Dropped']->removed_from?->toDateString())->toBe('2027-01-01')
        ->and($fields['Kept']->removed_from)->toBeNull()
        ->and($fields['Added']->source_field_id)->toBe($added->id);

    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);

    expect($running->fields()->count())->toBe(3);
});

it('leaves running templates alone when the change is for new templates only', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $running = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create(['program_id' => $programTemplate->program_id, 'program_template_id' => $programTemplate->id]));
    $this->actingAs(mealManager());

    app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput());
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), false);

    expect($running->fields()->count())->toBe(0);
});

it('copies the program template fields into a report template started from it', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = (function (): array {
        $fixture = placementFixture();

        return ['fixture' => $fixture, 'place' => collect(app(PlaceBridge::class)->placesOfProposal($fixture['proposals'][0]))->first(), 'targetIds' => [$fixture['targets'][0]->id]];
    })();
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $choice = ProgramTemplateField::factory()->create(['program_template_id' => $from->id, 'type' => ExtraFieldType::Choice, 'options' => ['A', 'B'], 'is_required' => true, 'sort_order' => 1]);

    $this->actingAs(mealManager());
    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, $from, $targetIds);

    $copy = $template->fields()->sole();

    expect($copy->source_field_id)->toBe($choice->id)
        ->and($copy->options)->toBe(['A', 'B'])
        ->and($copy->is_required)->toBeTrue()
        ->and($copy->label_en)->toBe($choice->label_en);
});

it('adds and removes a field from the program template page, MEAL Manager only', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());

    Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->set('fieldLabelEn', 'Venue safe?')
        ->set('fieldType', 'choice')
        ->set('fieldChoices', "Yes\nNo")
        ->set('fieldRequired', true)
        ->call('addField')
        ->assertHasNoErrors()
        ->assertSee('Venue safe?');

    $field = $programTemplate->fields()->sole();

    expect($field->options)->toBe(['Yes', 'No'])->and($field->is_required)->toBeTrue();

    Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->set('fieldLabelEn', 'Bad')
        ->set('fieldType', 'choice')
        ->set('fieldChoices', 'Only')
        ->call('addField')
        ->assertHasErrors('fieldChoices')
        ->call('removeField', $field->id);

    expect($programTemplate->fields()->count())->toBe(0);

    Livewire::actingAs($this->officer)->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->assertDontSee('data-test="add-field-form"', false);
});

it('keeps a copied field removed from a pending running template when the program template is applied again', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $running = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create(['program_id' => $programTemplate->program_id, 'program_template_id' => $programTemplate->id]));
    $this->actingAs(mealManager());

    app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput(['label_en' => 'Copied']));
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);
    $copy = $running->fields()->sole();

    app(RemoveReportTemplateField::class)->handle($running, $copy->id);
    app(SaveProgramTemplateField::class)->handle($programTemplate->fresh(), null, fieldInput(['label_en' => 'Other']));
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);

    expect($copy->fresh()->removed_from)->not->toBeNull()
        ->and($running->fields()->current()->pluck('label_en')->all())->toBe(['Other']);
});

it('deletes the unused copy on a pending running template when the program template drops the field, and keeps one holding a value', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $running = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create(['program_id' => $programTemplate->program_id, 'program_template_id' => $programTemplate->id, 'status' => 'pending']));
    $this->actingAs(mealManager());

    $unused = app(SaveProgramTemplateField::class)->handle($programTemplate, null, fieldInput(['label_en' => 'Unused']));
    $answered = app(SaveProgramTemplateField::class)->handle($programTemplate->fresh(), null, fieldInput(['label_en' => 'Answered']));
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);
    $copies = $running->fields()->get()->keyBy('label_en');
    Activity::withoutRecording(fn () => MonthlyReportFieldValue::factory()->create(['report_template_field_id' => $copies['Answered']->id, 'value' => '3']));

    app(RemoveProgramTemplateField::class)->handle($programTemplate->fresh(), $unused->id);
    app(RemoveProgramTemplateField::class)->handle($programTemplate->fresh(), $answered->id);
    app(ApplyProgramTemplate::class)->handle($programTemplate->fresh(), true);

    expect(ReportTemplateField::query()->whereKey($copies['Unused']->id)->exists())->toBeFalse()
        ->and($copies['Answered']->fresh()->removed_from)->not->toBeNull();
});

it('relabelling a field reaches the label a draft stored with its value, never a sent report\'s', function () {
    $this->actingAs(mealManager());
    $field = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['label_ar' => 'عنوان قديم']));
    $draft = Activity::withoutRecording(fn () => MonthlyReportFieldValue::factory()->create(['monthly_report_id' => fieldReport('2026-12-01')->id, 'report_template_field_id' => $field->id, 'label' => 'عنوان قديم', 'value' => '3']));
    $sent = Activity::withoutRecording(fn () => MonthlyReportFieldValue::factory()->create(['monthly_report_id' => fieldReport('2026-11-01', MonthlyReportStatus::Submitted)->id, 'report_template_field_id' => $field->id, 'label' => 'عنوان قديم', 'value' => '2']));

    app(SaveReportTemplateField::class)->handle($this->template, $field->id, fieldInput(['label_ar' => 'عنوان جديد']));

    expect($draft->fresh()->label)->toBe('عنوان جديد')
        ->and($sent->fresh()->label)->toBe('عنوان قديم');
});

it('allows one value per monthly slot and one per proposal slot at the database level', function () {
    $monthly = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id]);
    $quarterly = ReportTemplateField::factory()->quarterEnd()->create(['report_template_id' => $this->template->id]);
    $report = fieldReport();
    $make = fn (ReportTemplateField $field, ?int $proposalId) => MonthlyReportFieldValue::query()->create([
        'monthly_report_id' => $report->id, 'report_template_field_id' => $field->id, 'proposal_id' => $proposalId, 'label' => 'x', 'value' => '1',
    ]);

    $make($monthly, null);
    $make($quarterly, $this->january->id);
    $make($quarterly, $this->november->id);

    expect(fn () => $make($monthly, null))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => $make($quarterly, $this->january->id))->toThrow(UniqueConstraintViolationException::class);
});

it('clears draft values a changed choice list no longer allows and leaves submitted ones', function () {
    $this->actingAs(mealManager());
    $field = app(SaveReportTemplateField::class)->handle($this->template, null, fieldInput(['type' => 'choice', 'options' => ['A', 'B', 'C']]));
    $draft = fieldReport('2026-12-01');
    $submitted = fieldReport('2026-11-01', MonthlyReportStatus::Submitted);
    $values = fn (MonthlyReport $report, string $value) => MonthlyReportFieldValue::factory()->create(['monthly_report_id' => $report->id, 'report_template_field_id' => $field->id, 'value' => $value]);
    $inDraft = $values($draft, 'C');
    $inSubmitted = $values($submitted, 'C');

    app(SaveReportTemplateField::class)->handle($this->template, $field->id, fieldInput(['type' => 'choice', 'options' => ['A', 'B']]));

    expect($inDraft->fresh()->value)->toBeNull()
        ->and($inSubmitted->fresh()->value)->toBe('C');
});
