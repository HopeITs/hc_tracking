<?php

use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Enums\MonthlyReportStatus;
use App\Enums\QuestionResponder;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\NarrativeQuestion;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use App\Support\DefaultNarrativeQuestions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| "Accountability and feedback" is written by the governorate MEAL officer
| after the report is sent; the preparer writes the center questions.
*/

beforeEach(function () {
    $this->travelTo('2026-12-02 10:00:00');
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
        'start_date' => '2026-10-01',
        'end_date' => '2027-12-31',
    ], 'active');
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($row->place(), $row->proposal)->create());
    $this->center = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_en' => 'Activities implemented this month']);
    $this->meal = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_en' => 'Accountability and feedback', 'answered_by' => QuestionResponder::Meal]);
});

function mealReport(MonthlyReportStatus $status = MonthlyReportStatus::Draft): MonthlyReport
{
    $attributes = ['report_template_id' => test()->template->id, 'period' => '2026-11-01'];

    return Activity::withoutRecording(fn (): MonthlyReport => match ($status) {
        MonthlyReportStatus::Draft => MonthlyReport::factory()->create($attributes),
        default => MonthlyReport::factory()->submitted()->create([...$attributes, 'prepared_by' => test()->owner->id, 'submitted_by' => test()->owner->id]),
    });
}

function mealPage(MonthlyReport $report, $user)
{
    return Livewire::actingAs($user)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);
}

it('refuses a preparer who writes the meal answer while the report is a draft', function () {
    $report = mealReport();
    $this->actingAs($this->owner);

    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [['question_id' => $this->meal->id, 'answer' => 'x']]))
        ->toThrow(AuthorizationException::class);
    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [['question_id' => $this->center->id, 'answer' => 'Three sessions.']]);

    expect(MonthlyReportAnswer::query()->sole()->answer)->toBe('Three sessions.');
});

it('shows the meal question read only with the officer name while the report is a draft', function () {
    mealPage(mealReport(), $this->owner)
        ->assertSeeText('Accountability and feedback')
        ->assertSeeText(__('monthly_reports.meal_written_by', ['name' => 'Nour Officer']))
        ->assertSet('answers', [$this->center->id => '']);
});

it('names no one as the writer of the meal section when the governorate has no officer', function () {
    mealManager();
    MealCoverageAssignment::query()->delete();

    mealPage(mealReport(), $this->owner)
        ->assertSeeText(__('monthly_reports.approval.no_officer'))
        ->assertSeeText(__('monthly_reports.meal_written_unnamed'))
        ->assertDontSeeText(__('monthly_reports.meal_written_by', ['name' => 'Maha Manager']));
});

it('lets the validator write the meal answer after submit and nobody else', function () {
    $report = mealReport(MonthlyReportStatus::Submitted);

    $this->actingAs($this->owner);
    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Submitted, [['question_id' => $this->meal->id, 'answer' => 'x']]))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($this->officer);
    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Submitted, [['question_id' => $this->meal->id, 'answer' => 'No complaints received.']]);
    $answer = MonthlyReportAnswer::query()->sole();
    expect($answer->answer)->toBe('No complaints received.')->and($answer->question_text)->toBe($this->meal->text_ar);

    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Submitted, [['question_id' => $this->center->id, 'answer' => 'tampered']]))
        ->toThrow(AuthorizationException::class);
});

it('saves the meal answer typed by the validator on the page', function () {
    $report = mealReport(MonthlyReportStatus::Submitted);

    mealPage($report, $this->officer)
        ->assertSeeHtml('answers.'.$this->meal->id)
        ->set('answers.'.$this->meal->id, 'Feedback box checked.')
        ->assertHasNoErrors();

    expect(MonthlyReportAnswer::query()->sole()->answer)->toBe('Feedback box checked.');
    mealPage($report, $this->owner)->assertDontSeeHtml('wire:model.live.blur="answers.');
});

it('refuses to validate while a meal answer is empty', function () {
    $report = mealReport(MonthlyReportStatus::Submitted);
    $this->actingAs($this->officer);

    $message = null;
    try {
        approveThroughBothSteps($report, $this->officer);
    } catch (ValidationException $exception) {
        $message = collect($exception->errors())->flatten()->first();
    }

    expect($message)->toBe(__('monthly_reports.meal_section_required'))->and($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted);

    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Submitted, [['question_id' => $this->meal->id, 'answer' => 'Done.']]);
    approveThroughBothSteps($report, $this->officer);

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Validated);
});

it('does not list a meal question switched off after sending as still needed, as approving does not wait for it', function () {
    $report = mealReport(MonthlyReportStatus::Submitted);
    Activity::withoutRecording(fn () => MonthlyReportAnswer::query()->create([
        'monthly_report_id' => $report->id,
        'report_template_question_id' => $this->meal->id,
        'question_text' => 'Accountability and feedback',
        'answer' => null,
    ]));
    $this->meal->forceFill(['is_active' => false])->save();

    expect(mealPage($report, $this->officer)->instance()->progress['needed'])->not->toContain(__('monthly_reports.meal_section_required'));

    approveThroughBothSteps($report, $this->officer);

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Validated);
});

it('adds the two bank questions once, with their responder', function () {
    DefaultNarrativeQuestions::ensure();
    DefaultNarrativeQuestions::ensure();

    $activities = NarrativeQuestion::query()->where('text_en', 'Activities implemented this month')->sole();
    $accountability = NarrativeQuestion::query()->where('text_en', 'Accountability and feedback')->sole();

    expect($activities->answered_by)->toBe(QuestionResponder::Center)
        ->and($activities->text_ar)->toBe('الأنشطة المنفذة خلال هذا الشهر')
        ->and($accountability->answered_by)->toBe(QuestionResponder::Meal)
        ->and($accountability->text_ar)->toBe('المساءلة والتغذية الراجعة')
        ->and($accountability->frequency->value)->toBe('monthly');
});
