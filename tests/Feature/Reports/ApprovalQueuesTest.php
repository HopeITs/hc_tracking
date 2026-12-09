<?php

use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Notifications\Alerts\NotificationSettings;
use App\Support\EmployeeProfile;
use App\Support\MealCoverage;
use App\Support\Reporting\ActiveReports;
use App\Support\Reporting\ReportPlace;
use App\Support\Slots;
use Livewire\Livewire;

/*
| Every approval queue follows the two-step approval (Rami's answers,
| 2026-12-04): a sent report waits on the place's MEAL officer, then on the
| MEAL Manager for the final approval. The Report Tracker, the Desk "To
| validate" and "Needs you" panels and the report page's Next report all
| read MonthlyReport::validatableBy, so each lists exactly the reports
| waiting on its viewer.
*/

beforeEach(function () {
    $this->travelTo('2026-11-10 10:00:00');
    $this->city = insertHrCity('Latakia');
    $this->meal = mealManager();
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Olga', lastNameEn: 'Officer');
    $this->officer = userWithRole('MEAL', $this->officerEmployee);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
    $this->centerUser = userWithRole('Managers', insertHrEmployee());
    $this->template = aqTemplate($this->city, 'Step');

    // With the MEAL officer (step 1).
    $this->atOfficer = aqSent($this->template, '2026-09-01');

    // With the MEAL Manager (step 2): the officer approved it.
    $this->atManager = aqSent($this->template, '2026-10-01', ['officer_approved_at' => '2026-11-05 09:00:00', 'officer_approved_by' => $this->officer->id]);
    ActiveReports::forget();
});

function aqTemplate(int $cityId, string $name): ReportTemplate
{
    return Activity::withoutRecording(function () use ($cityId, $name): ReportTemplate {
        $place = new ReportPlace($cityId, Program::factory()->create()->id, insertHrCenter($cityId, $name.' Center'), false);
        $proposal = Proposal::factory()->create(['name' => $name.' Proposal', 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2027-06-30']);

        return ReportTemplate::factory()->confirmed()->forPlace($place, $proposal)->create();
    });
}

/**
 * A report the center sent, at the step its attributes say.
 *
 * @param  array<string, mixed>  $attributes
 */
function aqSent(ReportTemplate $template, string $period, array $attributes = []): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->submitted()->create([
        'report_template_id' => $template->id, 'period' => $period,
        'prepared_by' => test()->centerUser->id, 'submitted_by' => test()->centerUser->id,
        ...$attributes,
    ]));
}

function aqVacateMealManagerSlot(): void
{
    app(NotificationSettings::class)->save(['proposal_default_reviewers' => ['meal_manager' => null, 'finance_manager' => null, 'fundraising_manager' => null, 'ceo' => null]]);
    EmployeeProfile::forgetRememberedLookup();
    ActiveReports::forget();
}

test('the officer acts on step 1 only and the MEAL Manager on step 2 only', function () {
    expect($this->officer->can('approveAsOfficer', $this->atOfficer))->toBeTrue()
        ->and($this->officer->can('validate', $this->atManager))->toBeFalse()
        ->and($this->officer->can('approveAsOfficer', $this->atManager))->toBeFalse()
        ->and($this->meal->can('validate', $this->atManager))->toBeTrue()
        ->and($this->meal->can('validate', $this->atOfficer))->toBeFalse()
        ->and($this->meal->can('approveAsOfficer', $this->atOfficer))->toBeFalse();
});

test('the officer duties queue does not list a report already waiting on the MEAL Manager', function () {
    Livewire::actingAs($this->officer)->test('pages::active-reports.index')
        ->call('chooseKind', 'duties')
        ->assertSeeHtml('data-tracker-duty="monthly-'.$this->atOfficer->id.'"')
        ->assertDontSeeHtml('data-tracker-duty="monthly-'.$this->atManager->id.'"');
});

test('the MEAL Manager duties queue does not list a report still with the MEAL officer', function () {
    Livewire::actingAs($this->meal)->test('pages::active-reports.index')
        ->call('chooseKind', 'duties')
        ->assertSeeHtml('data-tracker-duty="monthly-'.$this->atManager->id.'"')
        ->assertDontSeeHtml('data-tracker-duty="monthly-'.$this->atOfficer->id.'"');
});

test('the Desk To validate panel lists only the reports at the viewer\'s step', function () {
    Livewire::actingAs($this->officer)->test('desk.panels.validate', ['size' => 'M'])
        ->assertSeeHtml('wire:key="v-'.$this->atOfficer->id.'"')
        ->assertDontSeeHtml('wire:key="v-'.$this->atManager->id.'"');

    Livewire::actingAs($this->meal)->test('desk.panels.validate', ['size' => 'M'])
        ->assertSeeHtml('wire:key="v-'.$this->atManager->id.'"')
        ->assertDontSeeHtml('wire:key="v-'.$this->atOfficer->id.'"');
});

test('the Desk Needs you panel asks each approver only for the reports at their step', function () {
    $keys = fn ($user): array => Livewire::actingAs($user)->test('desk.panels.needs', ['size' => 'L'])->instance()->decisions
        ->where('kind', 'validate')->pluck('key')->all();

    expect($keys($this->officer))->toBe(['report-'.$this->atOfficer->id])
        ->and($keys($this->meal))->toBe(['report-'.$this->atManager->id]);
});

test('the Needs me count on the monthly door counts only the reports the viewer can act on', function () {
    $counts = Livewire::actingAs($this->officer)->test('pages::active-reports.index')->instance()->doorCounts;

    expect($counts['monthly']['needs'])->toBe(1)
        ->and($counts['duties']['check'])->toBe(1);
});

test('the MEAL Manager\'s Next report skips reports still with the officer', function () {
    Livewire::actingAs($this->meal)->test('pages::monthly-reports.show', ['monthlyReport' => $this->atManager->fresh()])
        ->assertDontSeeHtml('data-next-to-validate="'.$this->atOfficer->id.'"');
});

test('where the place has no officer the MEAL Manager\'s one approval is final, so step 1 waits on him', function () {
    $homs = insertHrCity('Homs');
    $noOfficer = aqSent(aqTemplate($homs, 'Unassigned'), '2026-10-01');

    expect(MonthlyReport::query()->validatableBy($this->meal)->orderBy('id')->pluck('id')->all())->toBe([$this->atManager->id, $noOfficer->id])
        ->and(MonthlyReport::query()->validatableBy($this->officer)->pluck('id')->all())->toBe([$this->atOfficer->id])
        ->and($this->meal->can('validate', $noOfficer))->toBeTrue();
});

test('a place whose assigned officer cannot approve counts as having none: its report waits on the MEAL Manager', function () {
    $homs = insertHrCity('Homs');
    $cannotApprove = insertHrEmployee(firstNameEn: 'Cem', lastNameEn: 'Center');
    userWithRole('Managers', $cannotApprove);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($homs)->create(['employee_id' => $cannotApprove]));
    $template = aqTemplate($homs, 'Stuck');
    $report = aqSent($template, '2026-10-01');

    expect(MealCoverage::responsibleForPlaces([$template->place()]))->toBe([$this->meal->employee_id])
        ->and(MonthlyReport::query()->validatableBy($this->meal)->orderBy('id')->pluck('id')->all())->toBe([$this->atManager->id, $report->id])
        ->and($this->meal->can('validate', $report))->toBeTrue();

    Livewire::actingAs($this->meal)->test('pages::active-reports.index')
        ->call('chooseKind', 'duties')
        ->assertSeeHtml('data-tracker-duty="monthly-'.$report->id.'"');
});

test('with the MEAL Manager slot vacant the final step waits on another MEAL role holder, never the officer who approved', function () {
    aqVacateMealManagerSlot();
    $colleague = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Cora', lastNameEn: 'Colleague'));

    expect(Slots::holderOf('meal_manager'))->toBeNull()
        ->and(MonthlyReport::query()->validatableBy($this->officer)->pluck('id')->all())->toBe([$this->atOfficer->id])
        ->and(MonthlyReport::query()->validatableBy($colleague)->pluck('id')->all())->toBe([$this->atManager->id]);
});

test('the monthly grid tells a report with the MEAL officer from one with the MEAL Manager', function () {
    $rows = app(ActiveReports::class)->for($this->meal)->keyBy('id');

    expect($rows->get($this->atOfficer->id)?->state())->toBe('officer')
        ->and($rows->get($this->atOfficer->id)?->needsMe)->toBeFalse()
        ->and($rows->get($this->atManager->id)?->state())->toBe('manager')
        ->and($rows->get($this->atManager->id)?->needsMe)->toBeTrue();

    Livewire::actingAs($this->meal)->test('pages::active-reports.index')
        ->call('chooseKind', 'monthly')
        ->assertSeeHtml('data-tracker-cell="monthly-'.$this->atOfficer->id.'" data-step="officer"')
        ->assertSeeHtml('data-tracker-cell="monthly-'.$this->atManager->id.'" data-step="manager"')
        ->assertSeeText(__('active_reports.legend_with_officer'))
        ->assertSeeText(__('active_reports.legend_with_manager'));
});

test('a report the MEAL Manager returned to the officer shows as returned with a note and waits on the officer', function () {
    $returned = aqSent($this->template, '2026-08-01', [
        'manager_returned_at' => '2026-11-06 09:00:00', 'manager_returned_by' => $this->meal->id,
        'manager_return_reason' => 'Check the disability numbers again.',
    ]);
    ActiveReports::forget();

    $row = app(ActiveReports::class)->for($this->officer)->firstWhere('id', $returned->id);

    expect($row?->state())->toBe('returned')
        ->and($row?->needsCheck)->toBeTrue()
        ->and($row?->isBehind())->toBeFalse()
        ->and($row?->waitsOnMeal())->toBeTrue();
});

test('an old return to the officer no longer shows once the center sent the report again', function () {
    $resent = aqSent($this->template, '2026-08-01', [
        'manager_returned_at' => '2026-09-06 09:00:00', 'manager_returned_by' => $this->meal->id,
        'submitted_at' => '2026-09-20 09:00:00',
    ]);
    ActiveReports::forget();

    expect(app(ActiveReports::class)->for($this->officer)->firstWhere('id', $resent->id)?->state())->toBe('officer');
});

test('a report the place officer prepared himself goes to the MEAL Manager, whose one approval is final', function () {
    $ownWork = aqSent($this->template, '2026-08-01', ['prepared_by' => $this->officer->id]);

    expect($this->officer->can('approveAsOfficer', $ownWork))->toBeFalse()
        ->and($this->officer->can('return', $ownWork))->toBeFalse()
        ->and($this->meal->can('validate', $ownWork))->toBeTrue()
        ->and($this->meal->can('return', $ownWork))->toBeTrue()
        ->and(MonthlyReport::query()->validatableBy($this->meal)->pluck('id')->all())->toContain($ownWork->id)
        ->and(MonthlyReport::query()->validatableBy($this->officer)->pluck('id')->all())->not->toContain($ownWork->id);
});
