<?php

use App\Enums\ProposalStatus;
use App\Events\ReportTemplateConfirmed;
use App\Models\Activity;
use App\Models\MonthlyReport;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Support\MonthlyReportGenerator;
use App\Support\MonthlyReportPeriods;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;

/*
| A center's monthly reports are due only inside its own period (spec
| 2026-12-09 §5, plan "Review focus" #1). A row with two HR centers keeps
| running while one of them is stopped: the stopped center still owes the
| month it stopped in and nothing after it, the other keeps owing every month.
*/

beforeEach(fn () => $this->travelTo('2026-09-10 10:00:00'));

/**
 * A running row of an active 2026 proposal with two HR centers, the first
 * stopped on 15 June, and a confirmed template at each center.
 *
 * @return array{row: ProposalLocation, stopped: ReportTemplate, running: ReportTemplate}
 */
function mcpTwoCenters(): array
{
    return Activity::withoutRecording(function (): array {
        $proposal = Proposal::factory()->create([
            'status' => ProposalStatus::Active,
            'planned_date_begin' => '2026-01-01',
            'planned_date_end' => '2026-12-31',
            'actual_date_begin' => '2026-01-01',
            'actual_date_end' => '2026-12-31',
        ]);
        $row = ProposalLocation::factory()->active()->withCenters(2)->create(['proposal_id' => $proposal->id]);
        [$stoppedCenter, $runningCenter] = $row->centerIds();
        $row->centers()->where('center_id', $stoppedCenter)->update(['stopped_on' => '2026-06-15', 'stopped_reason' => 'Closed by HR']);
        $at = fn (int $centerId): ReportTemplate => ReportTemplate::factory()->confirmed()
            ->forPlace(new ReportPlace((int) $row->city_id, (int) $row->program_id, $centerId, false), $proposal)
            ->create();

        return ['row' => $row->fresh(), 'stopped' => $at($stoppedCenter), 'running' => $at($runningCenter)];
    });
}

/**
 * The months of the template's reports, as 'Y-m'.
 *
 * @return list<string>
 */
function mcpMonths(iterable $reports): array
{
    return array_values(collect($reports)->map(fn (MonthlyReport|CarbonImmutable $month): string => ($month instanceof MonthlyReport ? $month->period : $month)->format('Y-m'))->all());
}

test('the row keeps running while one of its two centers is stopped', function () {
    ['row' => $row] = mcpTwoCenters();

    expect($row->isRunning())->toBeTrue()
        ->and($row->hasStopped())->toBeFalse()
        ->and($row->periodEnd()->toDateString())->toBe('2026-12-31');
});

test('a stopped center gets its months up to the month it stopped in, the other center all of them', function () {
    ['stopped' => $stopped, 'running' => $running] = mcpTwoCenters();

    ReportTemplateConfirmed::dispatch($stopped->id);
    ReportTemplateConfirmed::dispatch($running->id);

    $window = app(MonthlyReportGenerator::class)->windowOf($stopped);

    expect($window[0]->toDateString())->toBe('2026-01-01')
        ->and($window[1]->toDateString())->toBe('2026-06-15')
        ->and(mcpMonths(MonthlyReport::query()->where('report_template_id', $stopped->id)->orderBy('period')->get()))
        ->toBe(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'])
        ->and(MonthlyReport::query()->where('report_template_id', $running->id)->count())->toBe(12);
});

test('months made before the stop stay, but only those inside the center\'s period are due, in PHP and in SQL alike', function () {
    ['stopped' => $stopped, 'running' => $running] = mcpTwoCenters();
    $generator = app(MonthlyReportGenerator::class);
    $generator->generate($stopped, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-01'));
    $generator->generate($running, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-01'));
    $due = ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'];
    $started = [...$due, '2026-07', '2026-08', '2026-09'];
    $required = fn (ReportTemplate $template): array => mcpMonths(MonthlyReport::query()
        ->where('report_template_id', $template->id)
        ->tap(MonthlyReportPeriods::whereRequired(...))
        ->orderBy('period')
        ->get());

    expect(MonthlyReport::query()->where('report_template_id', $stopped->id)->count())->toBe(12)
        ->and(mcpMonths(MonthlyReportPeriods::for($stopped)->requiredMonths()))->toBe($due)
        ->and($required($stopped))->toBe($due)
        ->and(mcpMonths(MonthlyReportPeriods::for($stopped)->openRequiredReports()))->toBe($due)
        ->and(mcpMonths(MonthlyReportPeriods::for($running)->requiredMonths()))->toBe($started)
        ->and($required($running))->toBe($started);
});

test('a draft after the stop month never holds the next submission back, and is not overdue', function () {
    ['stopped' => $stopped] = mcpTwoCenters();
    app(MonthlyReportGenerator::class)->generate($stopped, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-08-01'));
    $july = MonthlyReport::query()->where('report_template_id', $stopped->id)->whereDate('period', '2026-07-01')->sole();
    $periods = MonthlyReportPeriods::for($stopped);

    expect($periods->isRequired($july))->toBeFalse()
        ->and($periods->isOverdue($july))->toBeFalse()
        ->and($periods->isInsidePeriod(CarbonImmutable::parse('2026-06-01')))->toBeTrue()
        ->and($periods->isInsidePeriod(CarbonImmutable::parse('2026-07-01')))->toBeFalse();
});

test('a center that joined later owes nothing before the month it joined in', function () {
    ['row' => $row, 'running' => $running] = mcpTwoCenters();
    $row->centers()->where('center_id', $running->center_id)->update(['joined_on' => '2026-03-20']);
    app(MonthlyReportGenerator::class)->generate($running, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-04-01'));

    expect(mcpMonths(MonthlyReportPeriods::for($running)->requiredMonths()))->toBe(['2026-03', '2026-04'])
        ->and(app(MonthlyReportGenerator::class)->windowOf($running)[0]->toDateString())->toBe('2026-03-20');
});
