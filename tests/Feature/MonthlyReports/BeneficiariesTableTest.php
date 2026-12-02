<?php

use App\Actions\MonthlyReports\SaveMonthlyReportBeneficiaries;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\ProgramTemplates\ApplyProgramTemplate;
use App\Actions\ReportTemplates\StartReportTemplate;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use App\Models\MonthlyReportFile;
use App\Models\Program;
use App\Models\ProgramTemplate;
use App\Models\Project;
use App\Models\ReportTemplate;
use App\Support\Reporting\BeneficiaryLayout;
use App\Support\Reporting\PlaceBridge;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| The beneficiaries table of a monthly report: "Beneficiaries" (completed the
| full service) and "People reached this month", male / female / total /
| of whom with a disability, optionally split by the program's age groups.
*/

beforeEach(function () {
    $this->travelTo('2026-12-02 10:00:00');
    $city = insertHrCity('Aleppo');
    $ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $ownerEmployee);
    $officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($city)->create(['employee_id' => $officerEmployee]));
    $this->officer = userWithRole('MEAL', $officerEmployee);

    $this->project = Activity::withoutRecording(fn (): Project => Project::factory()->active()->create([
        'program_id' => Program::factory()->create()->id,
        'city_id' => $city,
        'center_id' => null,
        'user_id' => $ownerEmployee,
        'start_date' => '2026-10-01',
        'end_date' => '2026-12-31',
    ]));
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create(['project_id' => $this->project->id]));
});

function benReport(MonthlyReportStatus $status = MonthlyReportStatus::Draft): MonthlyReport
{
    $attributes = ['project_id' => test()->project->id, 'report_template_id' => test()->template->id, 'period' => '2026-10-01'];

    return Activity::withoutRecording(fn (): MonthlyReport => match ($status) {
        MonthlyReportStatus::Draft => MonthlyReport::factory()->create($attributes),
        MonthlyReportStatus::Submitted => MonthlyReport::factory()->submitted()->create([...$attributes, 'submitted_by' => test()->owner->id, 'prepared_by' => test()->owner->id]),
        MonthlyReportStatus::Validated => MonthlyReport::factory()->validated()->create([...$attributes, 'submitted_by' => test()->owner->id, 'prepared_by' => test()->owner->id]),
    });
}

function benTemplate(array $attributes): void
{
    test()->template->forceFill($attributes)->save();
}

it('saves the beneficiaries and the people reached rows of a draft', function () {
    $report = benReport();
    $this->actingAs($this->owner);

    app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 10, 'female' => 12, 'with_disability' => 3],
        ['kind' => 'reached', 'age_group' => null, 'male' => 20, 'female' => 22, 'with_disability' => 4],
    ]);

    $rows = MonthlyReportBeneficiary::query()->where('monthly_report_id', $report->id)->orderBy('kind')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->kind->value)->toBe('completed')
        ->and($rows[0]->total())->toBe(22)
        ->and($rows[1]->with_disability)->toBe(4);

    app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 11, 'female' => 12, 'with_disability' => 3],
    ]);

    expect(MonthlyReportBeneficiary::query()->count())->toBe(2)
        ->and(MonthlyReportBeneficiary::query()->where('kind', 'completed')->value('male'))->toBe(11);
});

it('shows each total as male plus female', function () {
    $report = benReport();

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->set('beneficiaries.completed.0.male', '10')
        ->set('beneficiaries.completed.0.female', '12')
        ->assertSeeHtml('data-beneficiary-total="completed-0">22<');
});

it('counts unfilled beneficiaries rows in the progress until both are saved', function () {
    $report = benReport();

    $page = Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report]);

    expect($page->instance()->progress['needed'])->toContain(trans_choice('monthly_reports.needed_beneficiaries', 2, ['count' => 2]));
    $total = $page->instance()->progress['total'];
    $done = $page->instance()->progress['done'];

    $page->set('beneficiaries.completed.0.male', '10')
        ->set('beneficiaries.completed.0.female', '12')
        ->set('beneficiaries.reached.0.male', '20')
        ->set('beneficiaries.reached.0.female', '22')
        ->assertHasNoErrors();

    expect($page->instance()->progress['needed'])->not->toContain(trans_choice('monthly_reports.needed_beneficiaries', 2, ['count' => 2]))
        ->and($page->instance()->progress['needed'])->not->toContain(trans_choice('monthly_reports.needed_beneficiaries', 1, ['count' => 1]))
        ->and($page->instance()->progress['total'])->toBe($total)
        ->and($page->instance()->progress['done'])->toBe($done + 2);
});

it('saves a row from the page', function () {
    $report = benReport();

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->set('beneficiaries.completed.0.male', '10')
        ->set('beneficiaries.completed.0.female', '12')
        ->set('beneficiaries.completed.0.with_disability', '3')
        ->assertHasNoErrors();

    expect(MonthlyReportBeneficiary::query()->where('monthly_report_id', $report->id)->sole()->only(['male', 'female', 'with_disability']))
        ->toBe(['male' => 10, 'female' => 12, 'with_disability' => 3]);
});

it('refuses more people with a disability than the total of the row', function () {
    $report = benReport();
    $this->actingAs($this->owner);

    expect(fn () => app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 3],
    ]))->toThrow(ValidationException::class, 'People with a disability can’t be more than the total of their row.');

    expect(MonthlyReportBeneficiary::query()->count())->toBe(0);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->set('beneficiaries.completed.0.male', '1')
        ->set('beneficiaries.completed.0.female', '1')
        ->set('beneficiaries.completed.0.with_disability', '3')
        ->assertHasErrors('beneficiaries.completed.0.with_disability');
});

it('leaves out the people reached row when the template turns it off', function () {
    benTemplate(['tracks_people_reached' => false]);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => benReport()])
        ->assertSeeHtml('data-beneficiary-row="completed-0"')
        ->assertDontSeeHtml('data-beneficiary-row="reached-0"');
});

it('shows the people reached row by default', function () {
    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => benReport()])
        ->assertSeeHtml('data-beneficiary-row="reached-0"')
        ->assertSee('Completed the full service');
});

it('splits each row by the template age groups with a total row', function () {
    benTemplate(['splits_by_age' => true, 'age_groups' => ['0–17', '18+']]);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => benReport()])
        ->assertSeeHtml('data-beneficiary-row="completed-0"')
        ->assertSeeHtml('data-beneficiary-row="completed-1"')
        ->assertSeeHtml('data-beneficiary-row="reached-1"')
        ->assertSeeHtml('data-beneficiary-sum="completed"')
        ->assertSee('0–17')
        ->set('beneficiaries.completed.0.male', '5')
        ->set('beneficiaries.completed.0.female', '1')
        ->set('beneficiaries.completed.1.male', '2')
        ->set('beneficiaries.completed.1.female', '2')
        ->assertSeeHtml('data-beneficiary-sum="completed">10<');
});

it('uses the default age groups when the template names none', function () {
    benTemplate(['splits_by_age' => true]);

    expect(BeneficiaryLayout::forReport(benReport())['age_groups'])
        ->toBe(['0–5', '6–12', '13–17', '18–24', '25–35', '36–59', '60+']);
});

it('snapshots the age groups at the first save', function () {
    benTemplate(['splits_by_age' => true, 'age_groups' => ['0–17', '18+']]);
    $report = benReport();
    $this->actingAs($this->owner);

    app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => '0–17', 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]);

    benTemplate(['age_groups' => ['0–9', '10+']]);

    expect(BeneficiaryLayout::forReport($report->fresh())['age_groups'])->toBe(['0–17', '18+']);

    expect(fn () => app(SaveMonthlyReportBeneficiaries::class)->handle($report->fresh(), $this->owner, [
        ['kind' => 'completed', 'age_group' => '0–9', 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]))->toThrow(ValidationException::class);
});

it('refuses to submit while a beneficiaries row is blank', function () {
    $report = benReport();
    $this->actingAs($this->owner);
    app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]);

    expect(fn () => app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft))
        ->toThrow(ValidationException::class, 'Fill every row of the beneficiaries table');

    app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'reached', 'age_group' => null, 'male' => 0, 'female' => 0, 'with_disability' => 0],
    ]);
    Activity::withoutRecording(fn () => MonthlyReportFile::factory()->create(['monthly_report_id' => $report->id, 'uploaded_by' => $this->owner->id]));

    expect(app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft)->status)->toBe(MonthlyReportStatus::Submitted);
});

it('is read only once the report is submitted', function () {
    $report = benReport(MonthlyReportStatus::Submitted);
    $this->actingAs($this->owner);

    expect(fn () => app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]))->toThrow(ValidationException::class);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->assertDontSeeHtml('data-beneficiary-input');
});

it('hides the table of a sent report that saved no beneficiaries and shows the saved figures otherwise', function () {
    $report = benReport(MonthlyReportStatus::Submitted);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->assertDontSeeHtml('data-monthly-report-beneficiaries');

    MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => 'completed', 'male' => 7, 'female' => 5, 'with_disability' => 0]);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->assertSeeHtml('data-monthly-report-beneficiaries')
        ->assertSeeHtml('data-beneficiary-total="completed-0">12<');
});

it('refuses a save from someone who cannot update the report', function () {
    $this->actingAs($this->officer);

    expect(fn () => app(SaveMonthlyReportBeneficiaries::class)->handle(benReport(), $this->officer, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]))->toThrow(AuthorizationException::class);
});

it('lets the MEAL Manager set the beneficiaries of a program template, which marks it unapplied', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());

    Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->assertSee('Beneficiaries reached')
        ->call('toggleTracksPeopleReached')
        ->call('toggleSplitsByAge')
        ->set('ageGroups', '0–17, 18–59, 60+')
        ->call('saveAgeGroups')
        ->assertHasNoErrors();

    $fresh = $programTemplate->fresh();

    expect($fresh->tracks_people_reached)->toBeFalse()
        ->and($fresh->splits_by_age)->toBeTrue()
        ->and($fresh->age_groups)->toBe(['0–17', '18–59', '60+'])
        ->and($fresh->has_unapplied_changes)->toBeTrue();
});

it('needs at least two age groups', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create(['splits_by_age' => true]));

    Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->set('ageGroups', 'only one')
        ->call('saveAgeGroups')
        ->assertHasErrors('ageGroups');

    expect($programTemplate->fresh()->age_groups)->toBeNull();
});

it('shows the beneficiaries settings read only to anyone but the MEAL Manager', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create(['splits_by_age' => true, 'age_groups' => ['0–17', '18+']]));

    Livewire::actingAs($this->officer)->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->assertSee('0–17')
        ->assertDontSeeHtml('data-test="age-groups-input"')
        ->call('toggleSplitsByAge')
        ->assertForbidden();

    expect($programTemplate->fresh()->splits_by_age)->toBeTrue();
});

it('carries the beneficiaries settings to running report templates only when asked', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create([
        'tracks_people_reached' => false, 'splits_by_age' => true, 'age_groups' => ['0–17', '18+'],
    ]));
    $running = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create([
        'program_id' => $programTemplate->program_id, 'program_template_id' => $programTemplate->id,
    ]));
    $this->actingAs(mealManager());

    app(ApplyProgramTemplate::class)->handle($programTemplate, false);

    expect($running->fresh()->tracks_people_reached)->toBeTrue()
        ->and($running->fresh()->splits_by_age)->toBeFalse();

    expect(app(ApplyProgramTemplate::class)->handle($programTemplate, true))->toBe(1);

    $running = $running->fresh();

    expect($running->tracks_people_reached)->toBeFalse()
        ->and($running->splits_by_age)->toBeTrue()
        ->and($running->age_groups)->toBe(['0–17', '18+']);
});

it('copies the beneficiaries settings into a report template started from a program template', function () {
    $fixture = placementFixture();
    $place = collect(app(PlaceBridge::class)->placesOfProposal($fixture['proposals'][0]))->first();
    $from = ProgramTemplate::factory()->create([
        'program_id' => $fixture['program']->id, 'tracks_people_reached' => false, 'splits_by_age' => true, 'age_groups' => ['0–17', '18+'],
    ]);

    $this->actingAs(mealManager());
    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, $from, [$fixture['targets'][0]->id])->fresh();

    expect($template->tracks_people_reached)->toBeFalse()
        ->and($template->splits_by_age)->toBeTrue()
        ->and($template->age_groups)->toBe(['0–17', '18+']);
});

it('puts the stored figure back and says why when a saved row is cleared', function () {
    $report = benReport();

    $page = Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->set('beneficiaries.completed.0.male', '10')
        ->set('beneficiaries.completed.0.female', '12')
        ->set('beneficiaries.completed.0.male', '')
        ->assertHasErrors('beneficiaries.completed.0.male')
        ->assertSet('beneficiaries.completed.0.male', 10)
        ->assertSee('Enter a number, 0 if none.');

    expect(MonthlyReportBeneficiary::query()->where('kind', 'completed')->value('male'))->toBe(10);

    $page->set('beneficiaries.completed.0.female', '')
        ->assertHasErrors('beneficiaries.completed.0.female')
        ->assertSet('beneficiaries.completed.0.female', 12);
});

it('hints when only one of male and female is entered', function () {
    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => benReport()])
        ->assertDontSeeHtml('data-beneficiary-hint="completed-0"')
        ->set('beneficiaries.completed.0.male', '4')
        ->assertSeeHtml('data-beneficiary-hint="completed-0"')
        ->assertSee('Enter both male and female (0 counts).')
        ->set('beneficiaries.completed.0.female', '0')
        ->assertDontSeeHtml('data-beneficiary-hint="completed-0"');
});

it('keeps one row per kind when there is no age split', function () {
    $report = benReport();
    $this->actingAs($this->owner);

    foreach ([1, 2] as $male) {
        app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
            ['kind' => 'completed', 'age_group' => null, 'male' => $male, 'female' => 0, 'with_disability' => 0],
        ]);
    }

    expect(MonthlyReportBeneficiary::query()->count())->toBe(1)
        ->and(MonthlyReportBeneficiary::query()->value('age_group'))->toBe('');
});

it('is read only once the report is validated', function () {
    $report = benReport(MonthlyReportStatus::Validated);
    $this->actingAs($this->owner);

    expect(fn () => app(SaveMonthlyReportBeneficiaries::class)->handle($report, $this->owner, [
        ['kind' => 'completed', 'age_group' => null, 'male' => 1, 'female' => 1, 'with_disability' => 0],
    ]))->toThrow(ValidationException::class);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->assertDontSeeHtml('data-beneficiary-input');

    expect(MonthlyReportBeneficiary::query()->count())->toBe(0);
});

it('turning the age split off ignores the typed age groups and keeps the stored ones', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create(['splits_by_age' => true, 'age_groups' => ['0–17', '18+']]));

    Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->set('ageGroups', 'only one')
        ->call('toggleSplitsByAge')
        ->assertHasNoErrors();

    $fresh = $programTemplate->fresh();

    expect($fresh->splits_by_age)->toBeFalse()
        ->and($fresh->age_groups)->toBe(['0–17', '18+']);
});
