<?php

use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\Project;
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

function mrpProject(int $cityId, ?int $ownerEmployee = null, string $start = '2026-07-01', string $end = '2027-01-31', string $name = 'Hope Center Aleppo'): Project
{
    return Activity::withoutRecording(fn (): Project => Project::factory()->active()->create([
        'name' => $name,
        'city_id' => $cityId,
        'center_id' => null,
        'user_id' => $ownerEmployee ?? test()->ownerEmployee,
        'start_date' => $start,
        'end_date' => $end,
    ]));
}

/**
 * A month of the project in the given status, with one line so it is a
 * required month (§13.1 item 2).
 *
 * @param  array<string, mixed>  $attributes
 */
function mrpMonth(Project $project, string $period, MonthlyReportStatus $status = MonthlyReportStatus::Draft, array $attributes = []): MonthlyReport
{
    return Activity::withoutRecording(function () use ($project, $period, $status, $attributes): MonthlyReport {
        $factory = match ($status) {
            MonthlyReportStatus::Draft => MonthlyReport::factory(),
            MonthlyReportStatus::Submitted => MonthlyReport::factory()->submitted(),
            MonthlyReportStatus::Validated => MonthlyReport::factory()->validated(),
        };
        $report = $factory->create(['project_id' => $project->id, 'period' => $period, ...$attributes]);
        MonthlyReportLine::factory()->create(['monthly_report_id' => $report->id]);

        return $report;
    });
}

test('the report page offers the next report waiting on the validator, never itself', function () {
    $this->travelTo('2026-11-20 10:00:00');
    $first = mrpProject($this->aleppo, name: 'Aleppo Center');
    $second = mrpProject($this->aleppo, name: 'Micro Aleppo');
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
