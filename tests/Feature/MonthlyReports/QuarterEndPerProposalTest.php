<?php

use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Livewire\Livewire;

/*
| Quarter-end narrative questions are asked per proposal, every three months
| from that proposal's own start month (MEAL Manager Q14, Q22). One template
| is shared by a January-start and a November-start proposal.
*/

beforeEach(function () {
    $this->travelTo('2027-01-05 10:00:00');
    $city = insertHrCity('Aleppo');
    $ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $ownerEmployee);
    $officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($city)->create(['employee_id' => $officerEmployee]));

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

    $this->monthly = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_en' => 'What went well?']);
    $this->quarterly = ReportTemplateQuestion::factory()->quarterEnd()->create(['report_template_id' => $this->template->id, 'text_en' => 'Quarter lessons?']);
});

function qepReport(string $month): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => test()->template->id, 'period' => $month]));
}

/**
 * @return list<array{0: int, 1: ?int}>
 */
function qepSlots(MonthlyReport $report): array
{
    return SaveMonthlyReportAnswers::slots($report)->map(fn (array $slot): array => [$slot['question']->id, $slot['proposal']?->id])->values()->all();
}

it('asks the quarter-end question in December once, for the January-start proposal only', function () {
    expect(qepSlots(qepReport('2026-12-01')))->toBe([[$this->monthly->id, null], [$this->quarterly->id, $this->january->id]]);
});

it('asks the quarter-end question in January for the November-start proposal only', function () {
    expect(qepSlots(qepReport('2027-01-01')))->toBe([[$this->monthly->id, null], [$this->quarterly->id, $this->november->id]]);
});

it('asks no quarter-end question in a month where no proposal of the template ends a quarter', function () {
    expect(qepSlots(qepReport('2026-11-01')))->toBe([[$this->monthly->id, null]]);
});

it('stops asking the quarter-end question once the proposal has ended, and asks again when it is extended', function () {
    // December 2026 is the twelfth month of the January-start proposal: a quarter end while it runs.
    $this->january->forceFill(['actual_date_end' => '2026-11-30'])->save();
    expect(qepSlots(qepReport('2026-12-01')))->toBe([[$this->monthly->id, null]]);

    $this->january->forceFill(['extended_date_end' => '2027-03-31'])->save();
    expect(qepSlots(MonthlyReport::query()->where('report_template_id', $this->template->id)->whereDate('period', '2026-12-01')->sole()))
        ->toBe([[$this->monthly->id, null], [$this->quarterly->id, $this->january->id]]);
});

it('stores one quarter-end answer per proposal and labels each block with the proposal', function () {
    $this->november->forceFill(['planned_date_begin' => '2026-10-20'])->save();
    $report = qepReport('2026-12-01');
    $this->actingAs($this->owner);

    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [
        ['question_id' => $this->quarterly->id, 'proposal_id' => $this->january->id, 'answer' => 'January lessons.'],
        ['question_id' => $this->quarterly->id, 'proposal_id' => $this->november->id, 'answer' => 'November lessons.'],
        ['question_id' => $this->monthly->id, 'proposal_id' => null, 'answer' => 'Fine.'],
    ]);
    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [
        ['question_id' => $this->quarterly->id, 'proposal_id' => $this->january->id, 'answer' => 'January lessons, edited.'],
    ]);

    $stored = MonthlyReportAnswer::query()->where('monthly_report_id', $report->id)->orderBy('id')->get();
    expect($stored)->toHaveCount(3)
        ->and($stored->firstWhere('proposal_id', $this->january->id)->answer)->toBe('January lessons, edited.')
        ->and($stored->firstWhere('proposal_id', $this->november->id)->answer)->toBe('November lessons.')
        ->and($stored->firstWhere('report_template_question_id', $this->monthly->id)->proposal_id)->toBeNull();

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()])
        ->assertSeeTextInOrder(['Quarter lessons?', 'January proposal', 'Quarter lessons?', 'November proposal'])
        ->assertSet('answers.'.$this->quarterly->id.'-'.$this->november->id, 'November lessons.');
});

it('saves a quarter-end answer typed on the page under its proposal', function () {
    $report = qepReport('2026-12-01');

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report])
        ->set('answers.'.$this->quarterly->id.'-'.$this->january->id, 'Lessons learned.')
        ->assertHasNoErrors();

    $answer = MonthlyReportAnswer::query()->sole();
    expect($answer->proposal_id)->toBe($this->january->id)->and($answer->answer)->toBe('Lessons learned.');
});

it('refuses an answer for a proposal whose quarter does not end that month', function () {
    $report = qepReport('2026-12-01');
    $this->actingAs($this->owner);

    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [
        ['question_id' => $this->quarterly->id, 'proposal_id' => $this->november->id, 'answer' => 'x'],
    ]))->toThrow(ModelNotFoundException::class);
    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [
        ['question_id' => $this->monthly->id, 'proposal_id' => $this->january->id, 'answer' => 'x'],
    ]))->toThrow(ModelNotFoundException::class);

    expect(MonthlyReportAnswer::query()->count())->toBe(0);
});

it('stops a second answer to the same slot at the database, monthly or per proposal', function () {
    $report = qepReport('2026-12-01');
    $row = fn (int $questionId, ?int $proposalId): MonthlyReportAnswer => MonthlyReportAnswer::query()->create([
        'monthly_report_id' => $report->id,
        'report_template_question_id' => $questionId,
        'proposal_id' => $proposalId,
        'question_text' => 'question',
    ]);

    $monthly = $row($this->monthly->id, null);
    $january = $row($this->quarterly->id, $this->january->id);
    $row($this->quarterly->id, $this->november->id);

    expect($monthly->fresh()->slot_proposal_id)->toBe(0)
        ->and($january->fresh()->slot_proposal_id)->toBe($this->january->id)
        ->and(fn () => $row($this->monthly->id, null))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => $row($this->quarterly->id, $this->january->id))->toThrow(UniqueConstraintViolationException::class);
});
