<?php

use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use Livewire\Livewire;

/*
| The monthly report page's validator walk. The Monthly Reports list is
| gone (everything is in the Report Tracker, see ActiveReportsTest).
*/

beforeEach(function () {
    $this->aleppo = insertHrCity('Aleppo');
    $this->ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $this->ownerEmployee);
});

/**
 * An active location row of its own proposal (named $name) whose centre is
 * not set (D-82).
 */
function mrpRow(int $cityId, ?int $ownerEmployee = null, string $start = '2026-07-01', string $end = '2027-01-31', string $name = 'Hope Center Aleppo'): ProposalLocation
{
    return placeRowFrom([
        'name' => $name,
        'city_id' => $cityId,
        'center_id' => null,
        'user_id' => $ownerEmployee ?? test()->ownerEmployee,
        'start_date' => $start,
        'end_date' => $end,
    ], 'active');
}

/**
 * The one template of the row's proposal, made at the row's place on first ask.
 */
function mrpTemplate(ProposalLocation $row): ReportTemplate
{
    return ReportTemplate::query()->whereHas('proposals', fn ($query) => $query->whereKey($row->proposal_id))->orderBy('id')->first()
        ?? Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->forPlace($row->place(), $row->proposal)->create());
}

/**
 * A month of the row in the given status, with one line so it is a
 * required month (§13.1 item 2).
 *
 * @param  array<string, mixed>  $attributes
 */
function mrpMonth(ProposalLocation $row, string $period, MonthlyReportStatus $status = MonthlyReportStatus::Draft, array $attributes = []): MonthlyReport
{
    return Activity::withoutRecording(function () use ($row, $period, $status, $attributes): MonthlyReport {
        $factory = match ($status) {
            MonthlyReportStatus::Draft => MonthlyReport::factory(),
            MonthlyReportStatus::Submitted => MonthlyReport::factory()->submitted(),
            MonthlyReportStatus::Validated => MonthlyReport::factory()->validated(),
        };
        $report = $factory->create(['report_template_id' => mrpTemplate($row)->id, 'period' => $period, ...$attributes]);
        MonthlyReportLine::factory()->create(['monthly_report_id' => $report->id]);

        return $report;
    });
}

test('the report page offers the next report waiting on the validator, never itself', function () {
    $this->travelTo('2026-11-20 10:00:00');
    $first = mrpRow($this->aleppo, name: 'Aleppo Center');
    $second = mrpRow($this->aleppo, name: 'Micro Aleppo');
    $current = mrpMonth($first, '2026-10-01', MonthlyReportStatus::Submitted, ['submitted_at' => '2026-11-15 09:00:00']);
    $next = mrpMonth($second, '2026-10-01', MonthlyReportStatus::Submitted, ['submitted_at' => '2026-10-20 09:00:00']);
    $meal = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Huda', lastNameEn: 'Meal'));

    Livewire::actingAs($meal)->test('pages::monthly-reports.show', ['monthlyReport' => $current])
        ->assertSeeHtml('data-next-to-validate="'.$next->id.'"');

    Livewire::actingAs($meal)->test('pages::monthly-reports.show', ['monthlyReport' => $next])
        ->assertSeeHtml('data-next-to-validate="'.$current->id.'"');

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $current])
        ->assertDontSeeHtml('data-next-to-validate');
});
