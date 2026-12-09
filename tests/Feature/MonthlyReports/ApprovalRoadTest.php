<?php

use App\Actions\Cities\AssignMealCoverage;
use App\Actions\MonthlyReports\ApproveMonthlyReportAsOfficer;
use App\Actions\MonthlyReports\ReturnMonthlyReport;
use App\Actions\MonthlyReports\ReturnMonthlyReportToOfficer;
use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Actions\MonthlyReports\SaveMonthlyReportLines;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Enums\IndicatorCollector;
use App\Enums\MealCoverageScope;
use App\Enums\MonthlyReportStatus;
use App\Enums\QuestionResponder;
use App\Enums\ReportStatus;
use App\Models\Activity;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use App\Notifications\RecipientResolver;
use App\Notifications\Recipients\MonthlyReportRecipients;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
| The whole road of a monthly report after Submit (two-step approval, Rami's
| answers 2026-12-04) for a center place and a field-work (city-wide) place,
| with a real line of each side, the MEAL question, mirrors and the
| notifications of every move.
*/

beforeEach(function () {
    $this->travelTo('2026-11-10 10:00:00');
    $this->city = insertHrCity('Aleppo');
    $this->ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $this->ownerEmployee);
    $this->meal = mealManager();
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    $this->officer = userWithRole('MEAL', $this->officerEmployee);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
});

/**
 * @return array{report: MonthlyReport, managerLine: MonthlyReportLine, mealLine: MonthlyReportLine, question: ReportTemplateQuestion}
 */
function aepSetup(bool $fieldWork): array
{
    $row = placeRowFrom([
        'program_id' => Program::factory()->create()->id,
        'city_id' => test()->city,
        'city_wide' => $fieldWork,
        'user_id' => test()->ownerEmployee,
        'start_date' => '2026-10-01',
        'end_date' => '2027-12-31',
    ], 'active');
    $template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($row->place(), $row->proposal)->create());
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $template->id, 'text_en' => 'Accountability and feedback', 'answered_by' => QuestionResponder::Meal]);
    $report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $template->id, 'period' => '2026-10-01']));

    return [
        'report' => $report,
        'managerLine' => aepLine($report, IndicatorCollector::ProjectTeam),
        'mealLine' => aepLine($report, IndicatorCollector::Meal),
        'question' => $question,
    ];
}

function aepLine(MonthlyReport $report, IndicatorCollector $by): MonthlyReportLine
{
    return Activity::withoutRecording(function () use ($report, $by): MonthlyReportLine {
        $library = LibraryIndicator::factory()->create();
        $line = MonthlyReportLine::factory()->create(['monthly_report_id' => $report->id, 'library_indicator_id' => $library->id, 'entered_by' => $by]);
        $indicator = Indicator::factory()->create(['library_indicator_id' => $library->id, 'measure' => $library->measure]);
        MonthlyReportLineShare::factory()->create(['monthly_report_line_id' => $line->id, 'plan_indicator_id' => PlanIndicator::factory()->forProposal()->create(['indicator_id' => $indicator->id])->id]);

        return $line;
    });
}

/** @return list<string> */
function aepMirrorStatuses(MonthlyReport $report): array
{
    return Report::query()->where('monthly_report_id', $report->id)->orderBy('id')->get()->map(fn (Report $mirror): string => $mirror->status->value)->unique()->values()->all();
}

/** @return list<int> */
function aepRecipients(string $event): array
{
    $activity = Activity::query()->where('event', $event)->latest('id')->firstOrFail();

    return array_keys(app(RecipientResolver::class)->resolve($activity)->priorities);
}

dataset('places', ['center' => [false], 'field work' => [true]]);

test('the whole road: send, officer fills and approves, manager returns, officer returns to center, resend, both approvals', function (bool $fieldWork) {
    ['report' => $report, 'managerLine' => $managerLine, 'mealLine' => $mealLine, 'question' => $question] = aepSetup($fieldWork);

    $this->actingAs($this->owner);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Draft, [['id' => $managerLine->id, 'value' => 4]]);
    fillBeneficiaries($report);
    app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);

    expect(aepMirrorStatuses($report))->toBe([ReportStatus::Reviewed->value])
        ->and(aepRecipients('monthly_report.submitted'))->toContain($this->officer->id)->not->toContain($this->owner->id);

    // The officer fills his part, approves.
    $this->actingAs($this->officer);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['id' => $mealLine->id, 'value' => 2]]);
    app(SaveMonthlyReportAnswers::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['question_id' => $question->id, 'answer' => 'Two complaints handled.']]);
    app(ApproveMonthlyReportAsOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);

    expect(aepRecipients('monthly_report.officer_approved'))->toContain($this->meal->id)->not->toContain($this->officer->id)
        ->and($this->officer->can('fillMealLines', $report->fresh()))->toBeFalse()
        ->and(fn () => app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['id' => $mealLine->id, 'value' => 9]]))->toThrow(AuthorizationException::class);

    // Manager returns to officer: MEAL part kept, officer may edit again.
    $this->actingAs($this->meal);
    app(ReturnMonthlyReportToOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Check the complaints count.');

    expect(aepRecipients('monthly_report.returned_to_officer'))->toContain($this->officer->id)->not->toContain($this->meal->id)
        ->and($mealLine->fresh()->value)->toEqual(2)
        ->and(MonthlyReportAnswer::query()->where('monthly_report_id', $report->id)->value('answer'))->toBe('Two complaints handled.')
        ->and(aepMirrorStatuses($report))->toBe([ReportStatus::Reviewed->value]);

    // Officer sends to the center: draft, mirrors draft, manager figures kept.
    $this->actingAs($this->officer);
    app(ReturnMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, 'Please recheck your number.');

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Draft)
        ->and(aepMirrorStatuses($report))->toBe([ReportStatus::Draft->value])
        ->and(aepRecipients('monthly_report.returned'))->toContain($this->owner->id)
        ->and($managerLine->fresh()->value)->toEqual(4);

    // Center fixes and resends.
    $this->actingAs($this->owner);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Draft, [['id' => $managerLine->id, 'value' => 5]]);
    app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);

    expect($report->fresh()->approvalStep())->toBe('officer');

    approveThroughBothSteps($report, $this->officer);

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Validated)
        ->and(aepMirrorStatuses($report))->toBe([ReportStatus::Approved->value])
        ->and(aepRecipients('monthly_report.validated'))->toContain($this->owner->id)->not->toContain($this->meal->id);
})->with('places');

test('the officer sees progress counting exactly what his approval needs', function (bool $fieldWork) {
    ['report' => $report, 'managerLine' => $managerLine, 'mealLine' => $mealLine, 'question' => $question] = aepSetup($fieldWork);
    $this->actingAs($this->owner);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Draft, [['id' => $managerLine->id, 'value' => 4]]);
    fillBeneficiaries($report);
    app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);

    $page = Livewire::actingAs($this->officer)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);
    $progress = $page->instance()->progress;

    expect($progress['total'])->toBe(2)->and($progress['done'])->toBe(0);

    $this->actingAs($this->officer);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['id' => $mealLine->id, 'value' => 2]]);
    app(SaveMonthlyReportAnswers::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['question_id' => $question->id, 'answer' => 'Done.']]);

    $page = Livewire::actingAs($this->officer)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);

    expect($page->instance()->progress['done'])->toBe(2)
        ->and($page->instance()->progress['needed'])->toBe([]);
    $page->call('openOfficerApproveModal')->call('approveAsOfficer')->assertHasNoErrors();
})->with('places');

test('a place officer outranks the governorate officer, and the governorate officer cannot approve that place', function () {
    ['report' => $report, 'managerLine' => $managerLine] = aepSetup(false);
    $placeOfficer = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Pia', lastNameEn: 'Place'));
    $this->actingAs($this->meal);
    $place = $report->template->place();
    app(AssignMealCoverage::class)->handle(MealCoverageScope::Place, ['city_id' => $place->cityId, 'program_id' => $place->programId, 'center_id' => $place->centerId, 'city_wide' => $place->cityWide], $placeOfficer->employee_id);

    $report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now(), 'submitted_by' => $this->owner->id, 'prepared_by' => $this->owner->id])->saveQuietly();

    expect($placeOfficer->can('approveAsOfficer', $report->fresh()))->toBeTrue()
        ->and($this->officer->can('approveAsOfficer', $report->fresh()))->toBeFalse()
        ->and($this->officer->can('fillMealLines', $report->fresh()))->toBeFalse();
});

test('officer = MEAL Manager: one approval is final, the page shows Validate and no officer approval', function () {
    ['report' => $report, 'managerLine' => $managerLine, 'mealLine' => $mealLine, 'question' => $question] = aepSetup(true);
    $this->actingAs($this->meal);
    app(AssignMealCoverage::class)->handle(MealCoverageScope::City, $this->city, $this->meal->employee_id);

    $this->actingAs($this->owner);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Draft, [['id' => $managerLine->id, 'value' => 4]]);
    fillBeneficiaries($report);
    app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);

    $this->actingAs($this->meal);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['id' => $mealLine->id, 'value' => 2]]);
    app(SaveMonthlyReportAnswers::class)->handle($report->fresh(), MonthlyReportStatus::Submitted, [['question_id' => $question->id, 'answer' => 'Done.']]);

    Livewire::actingAs($this->meal)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()])
        ->assertSeeHtml('data-test="validate-button"')
        ->assertDontSeeHtml('data-test="officer-approve-button"')
        ->assertSeeHtml('data-test="return-button"')
        ->call('openValidateModal')
        ->call('validateReport')
        ->assertHasNoErrors();

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Validated)
        ->and(aepMirrorStatuses($report))->toBe([ReportStatus::Approved->value]);
});

test('a sent report tells its officer and, so he can follow it, the MEAL Manager', function () {
    ['report' => $report, 'managerLine' => $managerLine] = aepSetup(false);
    $this->actingAs($this->owner);
    app(SaveMonthlyReportLines::class)->handle($report->fresh(), MonthlyReportStatus::Draft, [['id' => $managerLine->id, 'value' => 4]]);
    fillBeneficiaries($report);
    app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);

    $activity = Activity::query()->where('event', 'monthly_report.submitted')->sole();

    expect(app(MonthlyReportRecipients::class)->directEmployeeIds($activity))->toBe([$this->officerEmployee, $this->meal->employee_id]);
});
