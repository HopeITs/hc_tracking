<?php

use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\Supervision;
use App\Models\User;
use App\Support\MonthlyReportPreparers;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| Task 2.5: the template's main filler presses Send; the other fillers fill.
| A template with no stored main filler keeps the old rule (any preparer
| sends) so existing templates never get stuck.
*/

beforeEach(function () {
    $this->ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $cityId = insertHrCity('Aleppo');
    $row = placeRowFrom(['city_id' => $cityId, 'user_id' => $this->ownerEmployee], 'active');
    // Every governorate needs a MEAL officer who can approve before its reports can be sent (two-step approval).
    $officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    userWithRole('MEAL', $officerEmployee);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($cityId)->create(['employee_id' => $officerEmployee]));
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->forPlace($row->place(), $row->proposal)->create());
    $this->owner = userWithRole('Public Relations', $this->ownerEmployee);
    $this->draft = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create([
        'report_template_id' => $this->template->id, 'period' => '2026-10-01',
    ]));
});

function addTemplateFiller(ReportTemplate $template, User $user, bool $main): void
{
    Activity::withoutRecording(fn () => ReportTemplateFiller::factory()->create([
        'report_template_id' => $template->id, 'user_id' => $user->id, 'is_main' => $main,
    ]));
}

/**
 * A main filler is picked among users with an employee (the filler picker's rule).
 */
function mainFillerUser(): User
{
    return userWithRole('Public Relations', insertHrEmployee(firstNameEn: 'Main', lastNameEn: 'Filler'));
}

test('a helper filler fills the draft but cannot press Send', function () {
    $main = userWithRole('Public Relations', insertHrEmployee(firstNameEn: 'Mona', lastNameEn: 'Manager'));
    $helper = userWithRole('Public Relations');
    addTemplateFiller($this->template, $main, true);
    addTemplateFiller($this->template, $helper, false);

    expect($helper->can('open', [MonthlyReport::class, $this->template]))->toBeTrue()
        ->and($helper->can('update', $this->draft))->toBeTrue()
        ->and($helper->can('submit', $this->draft))->toBeFalse()
        ->and(fn () => Gate::forUser($helper)->authorize('submit', $this->draft))
        ->toThrow(AuthorizationException::class);
});

test('the main filler presses Send', function () {
    $main = mainFillerUser();
    addTemplateFiller($this->template, $main, true);

    expect($main->can('update', $this->draft))->toBeTrue()
        ->and($main->can('submit', $this->draft))->toBeTrue()
        ->and(app(MonthlyReportPreparers::class)->templateIdsFor($main))->toContain($this->template->id);
});

test('a responsible and a supervisor are refused Send once a main filler is stored', function () {
    $supervisorEmployee = insertHrEmployee(firstNameEn: 'Hadi', lastNameEn: 'Supervisor');
    Activity::withoutRecording(fn () => Supervision::factory()->create([
        'supervisor_employee_id' => $supervisorEmployee, 'supervisee_employee_id' => $this->ownerEmployee,
    ]));
    $supervisor = userWithRole('Public Relations', $supervisorEmployee);
    addTemplateFiller($this->template, mainFillerUser(), true);

    expect($supervisor->can('update', $this->draft))->toBeTrue()
        ->and($supervisor->can('submit', $this->draft))->toBeFalse()
        ->and($this->owner->can('update', $this->draft))->toBeTrue()
        ->and($this->owner->can('submit', $this->draft))->toBeFalse();
});

test('a main filler who cannot write reports does not block Send: any preparer may press it', function () {
    $main = userWithRole('Team Member', insertHrEmployee(firstNameEn: 'Tara', lastNameEn: 'Member'));
    addTemplateFiller($this->template, $main, true);

    expect(app(MonthlyReportPreparers::class)->mainFiller($this->template))->toBeNull()
        ->and($this->owner->can('submit', $this->draft))->toBeTrue();
});

test('without a stored main filler a responsible preparer can still press Send', function () {
    expect($this->owner->can('submit', $this->draft))->toBeTrue();
});

test('a user who is no filler and no preparer is refused everything', function () {
    $stranger = userWithRole('Public Relations');
    addTemplateFiller($this->template, mainFillerUser(), true);

    expect($stranger->can('update', $this->draft))->toBeFalse()
        ->and($stranger->can('submit', $this->draft))->toBeFalse();
});

test('the page tells a helper who presses Send and shows the main filler the button', function () {
    $main = userWithRole('Public Relations', insertHrEmployee(firstNameEn: 'Mona', lastNameEn: 'Manager'));
    $helper = userWithRole('Public Relations');
    addTemplateFiller($this->template, $main, true);
    addTemplateFiller($this->template, $helper, false);

    Livewire::actingAs($helper)->test('pages::monthly-reports.show', ['monthlyReport' => $this->draft])
        ->assertSee('Only '.e($main->name).' presses Send.', false)
        ->assertDontSee('data-test="submit-button"', false);

    Livewire::actingAs($main)->test('pages::monthly-reports.show', ['monthlyReport' => $this->draft])
        ->assertSee('data-test="submit-button"', false)
        ->assertDontSee('presses Send');
});

test('a helper who calls submitReport on a complete draft is refused with a toast; the main filler submits it', function () {
    $this->travelTo('2026-11-02 10:00:00');
    $main = mainFillerUser();
    $helper = userWithRole('Public Relations');
    addTemplateFiller($this->template, $main, true);
    addTemplateFiller($this->template, $helper, false);
    fillBeneficiaries($this->draft);
    $notAllowed = fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === __('monthly_reports.not_allowed');

    Livewire::actingAs($helper)->test('pages::monthly-reports.show', ['monthlyReport' => $this->draft->fresh()])
        ->call('submitReport')
        ->assertDispatched('toast-show', $notAllowed);

    expect($this->draft->fresh()->status)->toBe(MonthlyReportStatus::Draft)
        ->and($this->draft->fresh()->submitted_at)->toBeNull();

    Livewire::actingAs($main)->test('pages::monthly-reports.show', ['monthlyReport' => $this->draft->fresh()])
        ->call('submitReport')
        ->assertNotDispatched('toast-show', $notAllowed);

    expect($this->draft->fresh()->status)->toBe(MonthlyReportStatus::Submitted);
});

test('a main filler who is no longer active does not block Send: any preparer may press it', function () {
    $mainEmployee = insertHrEmployee(firstNameEn: 'Gone', lastNameEn: 'Manager');
    $main = userWithRole('Public Relations', $mainEmployee);
    $helper = userWithRole('Public Relations');
    addTemplateFiller($this->template, $main, true);
    addTemplateFiller($this->template, $helper, false);

    expect($helper->can('submit', $this->draft))->toBeFalse();

    $accountEmployee = DB::connection('hr')->table('users')->where('id', $main->hr_user_id)->value('employee_id');
    DB::connection('hr')->table('employees')->where('id', $accountEmployee)->update(['is_active' => false]);

    app()->forgetScopedInstances();

    expect($helper->can('submit', $this->draft))->toBeTrue()
        ->and($this->owner->can('submit', $this->draft))->toBeTrue();
});
