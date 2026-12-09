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
use App\Enums\QuestionResponder;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use App\Models\User;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\RecipientResolver;
use App\Notifications\Recipients\MonthlyReportRecipients;
use App\Support\EmployeeProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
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

function tsaDraft(string $period = '2026-10-01'): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create([
        'report_template_id' => test()->template->id,
        'period' => $period,
    ]));
}

/** Send a draft through the real Submit action as the center, the template's main filler. */
function tsaSubmit(MonthlyReport $report): MonthlyReport
{
    test()->template->fillers()->firstOrCreate(['user_id' => test()->center->id], ['is_main' => true]);
    test()->actingAs(test()->center);
    fillBeneficiaries($report);

    return app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);
}

function tsaPage(MonthlyReport $report, User $user): Testable
{
    return Livewire::actingAs($user)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);
}

/** @return list<int> the users the latest activity of the event reaches */
function tsaRecipients(string $event): array
{
    $activity = Activity::query()->where('event', $event)->latest('id')->firstOrFail();

    return array_keys(app(RecipientResolver::class)->resolve($activity)->priorities);
}

test('with the MEAL Manager slot vacant the officer cannot sign off his own approval; another MEAL holder does', function () {
    app(NotificationSettings::class)->save(['proposal_default_reviewers' => ['meal_manager' => null, 'finance_manager' => null, 'fundraising_manager' => null, 'ceo' => null]]);
    EmployeeProfile::forgetRememberedLookup();
    $report = tsaSent();
    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report, MonthlyReportStatus::Submitted);
    $report->refresh();
    $otherMeal = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Mia', lastNameEn: 'Meal'));

    expect($this->officer->can('validate', $report))->toBeFalse()
        ->and($this->officer->can('returnToOfficer', $report))->toBeFalse()
        ->and($otherMeal->can('validate', $report))->toBeTrue()
        ->and($otherMeal->can('returnToOfficer', $report))->toBeTrue()
        ->and(fn () => app(ValidateMonthlyReport::class)->handle($report, MonthlyReportStatus::Submitted))->toThrow(AuthorizationException::class);
});

test('an officer whose account cannot approve counts as no officer: Send is blocked and a report already sent goes to the MEAL Manager', function () {
    $this->officer->syncRoles(['Managers']);
    $alreadySent = tsaSent();

    expect(fn () => tsaSubmit(tsaDraft('2026-09-01')))->toThrow(ValidationException::class, __('monthly_reports.approval.no_officer'))
        ->and($this->meal->can('validate', $alreadySent))->toBeTrue();
});

test('a report sent again after a return to the center no longer shows the MEAL Manager\'s old note', function () {
    $report = tsaSubmit(tsaDraft());
    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);
    $this->actingAs($this->meal);
    app(ReturnMonthlyReportToOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Old note: check the disability numbers.');
    $this->actingAs($this->officer);
    app(ReturnMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Center must fix its numbers.');
    tsaSubmit($report->fresh());

    expect($report->fresh())->manager_returned_at->toBeNull()->manager_return_reason->toBeNull()->returned_at->toBeNull()->return_reason->toBeNull();

    tsaPage($report, $this->officer)
        ->assertDontSeeHtml('data-manager-return-note')
        ->assertDontSee('Old note: check the disability numbers.');
});

test('a center that resends a returned report clears the officer approval and the officer approves again', function () {
    $report = tsaSubmit(tsaDraft());
    $this->actingAs($this->officer);
    app(ReturnMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Center must fix its numbers.');
    tsaSubmit($report->fresh());

    expect($report->fresh()->approvalStep())->toBe('officer')
        ->and($this->officer->can('approveAsOfficer', $report->fresh()))->toBeTrue()
        ->and(fn () => app(ValidateMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted))->toThrow(AuthorizationException::class);
});

test('the program manager is not told about the MEAL steps, only about the approved report and its notes', function () {
    $programManager = userWithRole('Managers', $this->programManagerEmployee);
    $generalManager = userWithRole('General Manager', insertHrEmployee(firstNameEn: 'Gina', lastNameEn: 'General'));
    $otherMeal = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Mia', lastNameEn: 'Meal'));
    $report = tsaSubmit(tsaDraft());

    expect(tsaRecipients('monthly_report.submitted'))->not->toContain($programManager->id);

    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);

    // Only who must act hears of the MEAL steps: no oversight copy to the General Manager or other MEAL staff (user decision 2026-12-09).
    expect(tsaRecipients('monthly_report.officer_approved'))->toContain($this->meal->id)->not->toContain($programManager->id, $generalManager->id, $otherMeal->id);

    $this->actingAs($this->meal);
    app(ReturnMonthlyReportToOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Check the disability numbers again.');

    expect(tsaRecipients('monthly_report.returned_to_officer'))->toContain($this->officer->id)->not->toContain($programManager->id, $generalManager->id, $otherMeal->id);

    approveThroughBothSteps($report, $this->officer);

    expect(tsaRecipients('monthly_report.validated'))->toContain($programManager->id);

    $this->actingAs($programManager);
    app(AddMonthlyReportNote::class)->handle($report->fresh(), 'Good progress this month.');

    expect(tsaRecipients('monthly_report.note_added'))->toContain($this->officer->id, $this->meal->id, $this->center->id)->not->toContain($programManager->id);
});

test('every wrong role calling a workflow action directly is refused', function () {
    $otherCity = insertHrCity('Homs');
    $otherOfficer = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Hadi', lastNameEn: 'Homs'));
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($otherCity)->create(['employee_id' => $otherOfficer->employee_id]));
    $programManager = userWithRole('Managers', $this->programManagerEmployee);
    $report = tsaSent();

    $refused = function (User $user, Closure $move) use ($report): bool {
        $this->actingAs($user);
        try {
            $move($report->fresh());
        } catch (AuthorizationException) {
            return true;
        }

        return false;
    };

    $approve = fn (MonthlyReport $r) => app(ApproveMonthlyReportAsOfficer::class)->handle($r, MonthlyReportStatus::Submitted);
    $validate = fn (MonthlyReport $r) => app(ValidateMonthlyReport::class)->handle($r, MonthlyReportStatus::Submitted);
    $returnCenter = fn (MonthlyReport $r) => app(ReturnMonthlyReport::class)->handle($r, MonthlyReportStatus::Submitted, 'Ten chars or more.');
    $returnOfficer = fn (MonthlyReport $r) => app(ReturnMonthlyReportToOfficer::class)->handle($r, MonthlyReportStatus::Submitted, 'Ten chars or more.');

    expect($refused($otherOfficer, $approve))->toBeTrue()
        ->and($refused($otherOfficer, $returnCenter))->toBeTrue()
        ->and($refused($programManager, $approve))->toBeTrue()
        ->and($refused($programManager, $validate))->toBeTrue()
        ->and($refused($this->center, $approve))->toBeTrue()
        ->and($refused($this->center, $returnCenter))->toBeTrue()
        ->and($refused($this->meal, $approve))->toBeTrue()
        ->and($refused($this->meal, $validate))->toBeTrue()
        ->and($refused($this->meal, $returnCenter))->toBeTrue()
        ->and($refused($this->meal, $returnOfficer))->toBeTrue()
        ->and($refused($this->officer, $validate))->toBeTrue()
        ->and($refused($this->officer, $returnOfficer))->toBeTrue()
        ->and($refused($programManager, fn (MonthlyReport $r) => app(AddMonthlyReportNote::class)->handle($r, 'Too early note.')))->toBeTrue()
        ->and($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted)
        ->and($report->fresh()->officer_approved_at)->toBeNull();
});

test('two tabs: a final approval on a report the MEAL Manager returned to the officer meanwhile is stale, not refused', function () {
    $report = tsaSent();
    $this->actingAs($this->officer);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);
    $tab = tsaPage($report, $this->meal)->call('openValidateModal');

    $this->actingAs($this->meal);
    app(ReturnMonthlyReportToOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Check the disability numbers again.');

    $tab->call('validateReport')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === __('monthly_reports.stale'))
        ->assertSet('showValidateModal', false);

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted)
        ->and($report->fresh()->officer_approved_at)->toBeNull();
});

test('two tabs: an officer approval of a version the center sent again since the page rendered is stale', function () {
    $report = tsaSubmit(tsaDraft());
    $tab = tsaPage($report, $this->officer)->call('openOfficerApproveModal');

    $this->actingAs($this->officer);
    app(ReturnMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Center must fix its numbers.');
    $this->travel(1)->hour();
    tsaSubmit($report->fresh());

    $tab->call('approveAsOfficer')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === __('monthly_reports.stale'))
        ->assertSet('showOfficerApproveModal', false);

    expect($report->fresh()->officer_approved_at)->toBeNull();
});

test('two tabs: an officer approval of a report returned to the center meanwhile is stale', function () {
    $report = tsaSent();
    $tab = tsaPage($report, $this->officer)->call('openOfficerApproveModal');
    $this->actingAs($this->officer);
    app(ReturnMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Center must fix its numbers.');

    $tab->call('approveAsOfficer')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === __('monthly_reports.stale'))
        ->assertSet('showOfficerApproveModal', false);
});

test('two tabs: the officer approves twice, one approval is recorded', function () {
    $report = tsaSent();
    $first = tsaPage($report, $this->officer)->call('openOfficerApproveModal');
    $second = tsaPage($report, $this->officer)->call('openOfficerApproveModal');

    $first->call('approveAsOfficer')->assertHasNoErrors();
    $second->call('approveAsOfficer');

    expect(Activity::query()->where('event', 'monthly_report.officer_approved')->count())->toBe(1);
});

test('a refused officer approval shows its reason in the dialog', function () {
    $report = tsaSent();
    ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_en' => 'Accountability and feedback', 'answered_by' => QuestionResponder::Meal]);

    tsaPage($report, $this->officer)
        ->call('openOfficerApproveModal')
        ->call('approveAsOfficer')
        ->assertHasErrors('workflow')
        ->assertSee(__('monthly_reports.meal_section_required'));
});

test('a second press of the program manager\'s Seen (another tab) is quiet, not "not allowed"', function () {
    $programManager = userWithRole('Managers', $this->programManagerEmployee);
    $report = tsaSent();
    $report->forceFill(['status' => MonthlyReportStatus::Validated, 'validated_at' => now()])->saveQuietly();
    $first = tsaPage($report, $programManager);
    $second = tsaPage($report, $programManager);

    $first->call('markSeenAsProgramManager');
    $second->call('markSeenAsProgramManager')
        ->assertNotDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === __('monthly_reports.not_allowed'));

    expect($report->fresh()->program_manager_seen_by)->toBe($programManager->id);
});
