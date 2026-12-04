<?php

use App\Actions\Cities\AssignMealCoverage;
use App\Actions\MonthlyReports\AddMonthlyReportNote;
use App\Actions\MonthlyReports\ApproveMonthlyReportAsOfficer;
use App\Actions\MonthlyReports\MarkMonthlyReportSeenByProgramManager;
use App\Actions\MonthlyReports\ReturnMonthlyReport;
use App\Actions\MonthlyReports\ReturnMonthlyReportToOfficer;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\MonthlyReports\ValidateMonthlyReport;
use App\Enums\MealCoverageScope;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Notifications\Recipients\MonthlyReportRecipients;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| Two-step approval of a monthly report (Rami's answers, 2026-12-04): the
| governorate's MEAL officer approves first, the MEAL Manager gives the final
| approval or returns it to the officer; the program manager marks the
| approved report seen and leaves notes. A governorate with no officer cannot
| send its reports.
*/

beforeEach(function () {
    $this->travelTo('2026-11-10 10:00:00');
    $this->city = insertHrCity('Latakia');
    $this->programManagerEmployee = insertHrEmployee(firstNameEn: 'Antoine', lastNameEn: 'Manager');
    $this->program = Program::factory()->create(['manager_id' => $this->programManagerEmployee]);
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->create(['city_id' => $this->city, 'program_id' => $this->program->id]));
    $this->meal = mealManager();
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Olga', lastNameEn: 'Officer');
    $this->officer = userWithRole('MEAL', $this->officerEmployee);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
    $this->center = userWithRole('Managers', insertHrEmployee());
});

function tsaSent(): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->submitted()->create([
        'report_template_id' => test()->template->id,
        'period' => '2026-10-01',
        'prepared_by' => test()->center->id,
        'submitted_by' => test()->center->id,
    ]));
}

test('the officer approves first, then the MEAL Manager gives the final approval', function () {
    $report = tsaSent();

    expect($this->meal->can('validate', $report))->toBeFalse()
        ->and($this->officer->can('approveAsOfficer', $report))->toBeTrue()
        ->and($this->officer->can('validate', $report))->toBeFalse();

    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report, MonthlyReportStatus::Submitted);
    $report->refresh();

    expect($report->status)->toBe(MonthlyReportStatus::Submitted)
        ->and($report->officer_approved_by)->toBe($this->officer->id)
        ->and($report->approvalStep())->toBe('manager')
        ->and($this->officer->can('fillMealLines', $report))->toBeFalse()
        ->and($this->officer->can('return', $report))->toBeFalse()
        ->and($this->meal->can('validate', $report))->toBeTrue();

    $this->actingAs($this->meal);
    app(ValidateMonthlyReport::class)->handle($report, MonthlyReportStatus::Submitted);

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Validated)
        ->and($report->fresh()->validated_by)->toBe($this->meal->id);
});

test('the MEAL Manager returns to the officer with a note, and the officer may return it to the center', function () {
    $report = tsaSent();
    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report, MonthlyReportStatus::Submitted);

    $this->actingAs($this->meal);
    expect(fn () => app(ReturnMonthlyReportToOfficer::class)->handle($report, MonthlyReportStatus::Submitted, 'short'))
        ->toThrow(ValidationException::class);
    app(ReturnMonthlyReportToOfficer::class)->handle($report, MonthlyReportStatus::Submitted, 'Check the disability numbers again.');
    $report->refresh();

    expect($report->status)->toBe(MonthlyReportStatus::Submitted)
        ->and($report->officer_approved_at)->toBeNull()
        ->and($report->manager_return_reason)->toBe('Check the disability numbers again.')
        ->and($this->officer->can('fillMealLines', $report))->toBeTrue()
        ->and($this->meal->can('return', $report))->toBeFalse();

    $this->actingAs($this->officer);
    app(ReturnMonthlyReport::class)->handle($report, MonthlyReportStatus::Submitted, 'The center must fix its numbers.');

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Draft);
});

test('a place whose officer is the MEAL Manager himself needs one approval', function () {
    $report = tsaSent();
    $this->actingAs($this->meal);
    app(AssignMealCoverage::class)->handle(MealCoverageScope::City, $this->city, $this->meal->employee_id);

    expect($this->meal->can('approveAsOfficer', $report))->toBeFalse()
        ->and($this->meal->can('validate', $report))->toBeTrue();

    app(ValidateMonthlyReport::class)->handle($report, MonthlyReportStatus::Submitted);

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Validated);
});

test('a governorate with no MEAL officer cannot send its reports', function () {
    MealCoverageAssignment::query()->delete();
    $draft = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $this->template->id, 'period' => '2026-10-01']));
    $this->template->fillers()->create(['user_id' => $this->center->id, 'is_main' => true]);

    $this->actingAs($this->center);

    expect(fn () => app(SubmitMonthlyReport::class)->handle($draft, MonthlyReportStatus::Draft))
        ->toThrow(ValidationException::class, 'This governorate has no MEAL officer yet, so the report cannot be sent.');

    expect($draft->fresh()->status)->toBe(MonthlyReportStatus::Draft);
});

test('the program manager marks an approved report seen and leaves a note; nobody else can', function () {
    $report = tsaSent();
    $programManager = userWithRole('Managers', $this->programManagerEmployee);

    expect($programManager->can('addNote', $report))->toBeFalse();

    $report->forceFill(['status' => MonthlyReportStatus::Validated, 'validated_at' => now()])->saveQuietly();

    expect($this->officer->can('addNote', $report))->toBeFalse()
        ->and($programManager->can('markSeenAsProgramManager', $report))->toBeTrue();

    $this->actingAs($programManager);
    app(MarkMonthlyReportSeenByProgramManager::class)->handle($report);
    app(AddMonthlyReportNote::class)->handle($report, 'Good progress on the training sessions.');

    expect($report->fresh()->program_manager_seen_by)->toBe($programManager->id)
        ->and($report->notes()->pluck('body')->all())->toBe(['Good progress on the training sessions.'])
        ->and($programManager->can('markSeenAsProgramManager', $report->fresh()))->toBeFalse();

    $this->actingAs($this->officer);
    expect(fn () => app(AddMonthlyReportNote::class)->handle($report, 'Not mine to add.'))->toThrow(AuthorizationException::class);
});

test('the officer approval tells the MEAL Manager and a return tells the officer', function () {
    $report = tsaSent();
    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report, MonthlyReportStatus::Submitted);
    $this->actingAs($this->meal);
    app(ReturnMonthlyReportToOfficer::class)->handle($report, MonthlyReportStatus::Submitted, 'Check the disability numbers again.');

    $recipients = app(MonthlyReportRecipients::class);
    $approved = Activity::query()->where('event', 'monthly_report.officer_approved')->sole();
    $returned = Activity::query()->where('event', 'monthly_report.returned_to_officer')->sole();

    expect($recipients->directEmployeeIds($approved))->toBe([$this->meal->employee_id])
        ->and($recipients->directEmployeeIds($returned))->toBe([$this->officerEmployee]);
});

test('the report page shows each person their step: officer approval, then final approval, then the program manager', function () {
    $report = tsaSent();
    $page = fn (User $user) => Livewire::actingAs($user)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);

    $page($this->officer)
        ->assertSeeHtml('data-test="officer-approve-button"')
        ->assertDontSeeHtml('data-test="validate-button"')
        ->call('openOfficerApproveModal')
        ->call('approveAsOfficer')
        ->assertHasNoErrors();

    expect($report->fresh()->officer_approved_at)->not->toBeNull();

    $page($this->meal)
        ->assertSee('Give final approval')
        ->assertSeeHtml('data-test="return-to-officer-button"')
        ->call('openReturnToOfficerModal')
        ->set('managerReturnReason', 'Check the disability numbers again.')
        ->call('returnToOfficer')
        ->assertHasNoErrors();

    $page($this->officer)->assertSeeHtml('data-manager-return-note')->assertSee('Check the disability numbers again.');

    $report->forceFill(['status' => MonthlyReportStatus::Validated, 'validated_at' => now()])->saveQuietly();

    $page(userWithRole('Managers', $this->programManagerEmployee))
        ->assertSeeHtml('data-test="pm-seen-button"')
        ->set('noteBody', 'Good progress this month.')
        ->call('addNote')
        ->assertHasNoErrors()
        ->assertSee('Good progress this month.');
});
