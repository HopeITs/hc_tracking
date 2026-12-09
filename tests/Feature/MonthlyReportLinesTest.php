<?php

use App\Actions\MonthlyReports\RefreshMonthlyReportLines;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\ReportTemplates\ConfirmReportTemplate;
use App\Actions\ReportTemplates\JoinReportTemplate;
use App\Actions\ReportTemplates\RetireReportTemplateLine;
use App\Actions\ReportTemplates\SaveReportTemplateLine;
use App\Enums\CollectionFrequency;
use App\Enums\DonorAttribution;
use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportStatus;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Notifications\Alerts\NotificationSettings;
use App\Support\MonthlyReportGenerator;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportPeriods;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\ActiveReports;
use App\Support\ReportTemplatePrefiller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| These tests count days on a Monday-to-Friday week with a 5 working day
| report deadline; the site default is now Sunday to Thursday and 3 days.
*/
beforeEach(fn () => app(NotificationSettings::class)->save(['working_days' => [1, 2, 3, 4, 5], 'monthly_report_due_working_days' => 5]));

/*
| The lines of a monthly report (contracts §13 "Lines of month M", §13.1
| items 1–2, D-38, D-46, D-48): confirmed and due template lines inside
| their target's window, one line per library indicator with one share per
| target, and MonthlyReportPeriods' months, sequencing and due dates.
*/

beforeEach(fn () => $this->travelTo('2026-10-16 10:00:00'));

/**
 * An active location row (Nov 2026 – Dec 2027) in a program of the given
 * attribution mode, of a donor-approved proposal over the same period, and a
 * confirmed template at its place.
 *
 * @return array{row: ProposalLocation, proposal: Proposal, template: ReportTemplate}
 */
function mrlFixture(DonorAttribution $attribution = DonorAttribution::Shared, ?int $responsibleEmployeeId = null): array
{
    return Activity::withoutRecording(function () use ($attribution, $responsibleEmployeeId): array {
        $program = Program::factory()->create(['donor_attribution' => $attribution]);
        $proposal = mrlActiveProposal('2026-11-01', '2027-12-31');
        $row = placeRowFrom([
            'program_id' => $program->id,
            'start_date' => '2026-11-01',
            'end_date' => '2027-12-31',
            'target_beneficiaries' => 100,
            ...($responsibleEmployeeId === null ? [] : ['user_id' => $responsibleEmployeeId]),
        ], 'active', $proposal);
        $template = ReportTemplate::factory()->confirmed()->forPlace($row->place(), $proposal)->create();

        return ['row' => $row, 'proposal' => $proposal, 'template' => $template];
    });
}

function mrlActiveProposal(string $begin, string $end): Proposal
{
    return Activity::withoutRecording(fn (): Proposal => Proposal::factory()->create([
        'status' => ProposalStatus::Active,
        'actual_date_begin' => $begin,
        'actual_date_end' => $end,
    ]));
}

/**
 * A donor-approved proposal over the given dates with a row of its own at
 * the row's place.
 */
function mrlProposal(ProposalLocation $row, string $begin = '2026-11-01', string $end = '2027-12-31', int $beneficiaries = 100): Proposal
{
    $proposal = mrlActiveProposal($begin, $end);
    placeRowFrom([
        'program_id' => $row->program_id,
        'city_id' => $row->city_id,
        'center_id' => $row->centerIds()[0] ?? null,
        'city_wide' => (bool) $row->city_wide,
        'target_beneficiaries' => $beneficiaries,
    ], 'active', $proposal);

    return $proposal;
}

/**
 * A confirmed template line (Nov 2026 – Dec 2027) for a new target of the
 * proposal on the given library entry, monthly unless the attributes say
 * otherwise. Pass 'status' => 'pending' or 'retired' to change its status.
 *
 * @param  array<string, mixed>  $attributes
 */
function mrlLine(ReportTemplate $template, Proposal $proposal, ?LibraryIndicator $library = null, array $attributes = []): ReportTemplateLine
{
    return Activity::withoutRecording(function () use ($template, $proposal, $library, $attributes): ReportTemplateLine {
        $library ??= LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Monthly]);
        $indicator = Indicator::factory()->create(['library_indicator_id' => $library->id]);
        $row = ProposalLocation::query()->where('proposal_id', $proposal->id)->orderBy('id')->firstOrFail();
        $target = PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'proposal_location_id' => $row->id]);
        $status = $attributes['status'] ?? 'confirmed';
        unset($attributes['status']);

        $line = ReportTemplateLine::factory()->confirmed()->create([
            'report_template_id' => $template->id,
            'plan_indicator_id' => $target->id,
            'schedule' => 'library_default',
            'effective_from' => '2026-11-01',
            'effective_to' => '2027-12-01',
            ...$attributes,
        ]);

        $line->forceFill(['status' => $status])->save();

        return $line;
    });
}

function mrlReport(ProposalLocation $row, string $month, MonthlyReportStatus $status = MonthlyReportStatus::Draft): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create([
        'report_template_id' => templatesOfRow($row)->orderBy('id')->value('id'),
        'period' => CarbonImmutable::parse($month)->startOfMonth()->toDateString(),
        'status' => $status,
    ]));
}

/**
 * The periods of the first template at the row's place, read afresh.
 */
function mrlPeriods(ProposalLocation $row): MonthlyReportPeriods
{
    return MonthlyReportPeriods::for(templatesOfRow($row)->orderBy('id')->firstOrFail());
}

/**
 * @return array{lines: int, shares: int}
 */
function mrlBuild(MonthlyReport $report): array
{
    return app(MonthlyReportLineBuilder::class)->build($report);
}

/**
 * The months (Y-m) between Nov 2026 and Dec 2027 whose draft gets a line.
 *
 * @return list<string>
 */
function mrlMonthsWithLines(ProposalLocation $row): array
{
    $months = [];

    for ($month = CarbonImmutable::parse('2026-11-01'); $month->lessThanOrEqualTo(CarbonImmutable::parse('2027-12-01')); $month = $month->addMonth()) {
        if (mrlBuild(mrlReport($row, $month->toDateString()))['lines'] > 0) {
            $months[] = $month->format('Y-m');
        }
    }

    return $months;
}

test('a monthly line reaches every month of its window', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal, attributes: ['effective_to' => '2027-02-01']);

    expect(mrlMonthsWithLines($row))->toBe(['2026-11', '2026-12', '2027-01', '2027-02']);
});

test('a quarterly line is due every third month counted from its first month', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal, LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Quarterly]));

    expect(mrlMonthsWithLines($row))->toBe(['2027-01', '2027-04', '2027-07', '2027-10']);
});

test('a 12-month follow-up line is due in month 13 only', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal, LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::FollowUp, 'follow_up_months' => 12]));

    expect(mrlMonthsWithLines($row))->toBe(['2027-11']);
});

test('pending lines, lines retired before the month, and targets whose window does not cover the month give no line', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal, attributes: ['status' => 'pending']);
    mrlLine($template, $proposal, attributes: ['status' => 'retired', 'effective_to' => '2026-11-01']);
    mrlLine($template, mrlProposal($row, '2027-06-01', '2027-12-31'));

    expect(mrlBuild(mrlReport($row, '2026-12-01')))->toBe(['lines' => 0, 'shares' => 0])
        ->and(MonthlyReportLine::query()->count())->toBe(0);
});

test('targets of one library indicator share one line, with one share per target, in both attribution modes', function (DonorAttribution $attribution, int $lineDenominator) {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture($attribution);
    $library = LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Monthly]);
    $first = mrlLine($template, $proposal, $library, ['fixed_denominator' => 100]);
    $second = mrlLine($template, mrlProposal($row, beneficiaries: 60), $library, ['fixed_denominator' => 60]);
    mrlLine($template, $proposal);

    $built = mrlBuild($report = mrlReport($row, '2026-12-01'));

    $line = $report->lines()->where('library_indicator_id', $library->id)->sole();
    $shares = $line->shares()->orderBy('id')->get();

    expect($built)->toBe(['lines' => 2, 'shares' => 3])
        ->and($line->fixed_denominator)->toBe($lineDenominator)
        ->and($line->entered_by)->toBe(IndicatorCollector::ProjectTeam)
        ->and($shares->pluck('plan_indicator_id')->all())->toBe([$first->plan_indicator_id, $second->plan_indicator_id])
        ->and($shares->pluck('fixed_denominator')->all())->toBe([100, 60]);
})->with([
    'shared: the highest' => [DonorAttribution::Shared, 100],
    'split: the sum' => [DonorAttribution::Split, 160],
]);

test('a line is entered by MEAL when any of its template lines is', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    $mixed = LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Monthly]);
    mrlLine($template, $proposal, $mixed, ['entered_by' => IndicatorCollector::ProjectTeam]);
    mrlLine($template, mrlProposal($row), $mixed, ['entered_by' => IndicatorCollector::Meal]);
    $team = mrlLine($template, $proposal, attributes: ['entered_by' => IndicatorCollector::ProjectTeam]);

    mrlBuild($report = mrlReport($row, '2026-12-01'));

    expect($report->lines()->where('library_indicator_id', $mixed->id)->sole()->entered_by)->toBe(IndicatorCollector::Meal)
        ->and($report->lines()->where('library_indicator_id', $team->planIndicator->indicator->library_indicator_id)->sole()->entered_by)->toBe(IndicatorCollector::ProjectTeam);
});

test('building again adds nothing', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal);
    $report = mrlReport($row, '2026-12-01');

    expect(mrlBuild($report))->toBe(['lines' => 1, 'shares' => 1])
        ->and(mrlBuild($report))->toBe(['lines' => 0, 'shares' => 0])
        ->and(MonthlyReportLine::query()->count())->toBe(1)
        ->and(MonthlyReportLineShare::query()->count())->toBe(1);
});

test('a later proposal reaches drafts only through a rebuild, and a submitted report gets nothing', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    $library = LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Monthly]);
    mrlLine($template, $proposal, $library);
    mrlBuild($december = mrlReport($row, '2026-12-01'));
    mrlBuild($january = mrlReport($row, '2027-01-01'));
    Activity::withoutRecording(fn () => $december->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now()])->save());

    mrlLine($template, mrlProposal($row), $library);

    expect($january->lines()->sole()->shares()->count())->toBe(1)
        ->and(mrlBuild($january))->toBe(['lines' => 0, 'shares' => 1])
        ->and($january->lines()->sole()->shares()->count())->toBe(2)
        ->and(mrlBuild($december))->toBe(['lines' => 0, 'shares' => 0])
        ->and($december->lines()->sole()->shares()->count())->toBe(1)
        ->and(mrlBuild(mrlReport($row, '2027-02-01', MonthlyReportStatus::Validated)))->toBe(['lines' => 0, 'shares' => 0]);
});

test('building runs in a fixed number of queries, whatever the number of lines', function () {
    $count = function (int $lines): int {
        ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();

        for ($i = 0; $i < $lines; $i++) {
            mrlLine($template, $proposal);
        }

        $report = mrlReport($row, '2026-12-01');
        DB::flushQueryLog();
        DB::enableQueryLog();
        mrlBuild($report);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($count(1))->toBe($count(4));
});

test('required months are the generated months that have started, with or without lines', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal, attributes: ['schedule' => 'selected_months', 'schedule_months' => [11, 1]]);
    foreach (['2026-11-01', '2026-12-01', '2027-01-01', '2027-02-01'] as $month) {
        mrlBuild(mrlReport($row, $month));
    }
    $this->travelTo('2027-01-10 10:00:00');

    $periods = mrlPeriods($row);
    $format = fn (array $months): array => array_map(fn (CarbonImmutable $month): string => $month->format('Y-m'), $months);

    expect($format($periods->months()))->toBe(['2026-11', '2026-12', '2027-01', '2027-02'])
        ->and($format($periods->requiredMonths()))->toBe(['2026-11', '2026-12', '2027-01'])
        ->and($format(array_map(fn (MonthlyReport $report): CarbonImmutable => $report->period, $periods->openRequiredReports())))->toBe(['2026-11', '2026-12', '2027-01']);
});

test('a report cannot be submitted before the last working day of its month', function () {
    ['row' => $row] = mrlFixture();
    $november = mrlReport($row, '2026-11-01');

    $this->travelTo('2026-11-27 18:00:00');
    expect(mrlPeriods($row)->canSubmit($november))->toBe(__('monthly_reports.submit_too_early'));

    // Monday 30 November is the last working day of November.
    $this->travelTo('2026-11-30 08:00:00');
    expect(mrlPeriods($row)->canSubmit($november))->toBeNull();
});

test('every earlier month still in draft must be submitted first, the earliest named, a line-less month too', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal, attributes: ['schedule' => 'selected_months', 'schedule_months' => [11, 1]]);
    foreach (['2026-11-01', '2026-12-01', '2027-01-01'] as $month) {
        mrlBuild(mrlReport($row, $month));
    }
    $november = reportsOfRow($row)->where('period', '2026-11-01')->sole();
    $december = reportsOfRow($row)->where('period', '2026-12-01')->sole();
    $january = reportsOfRow($row)->where('period', '2027-01-01')->sole();
    $this->travelTo('2027-01-29 08:00:00');
    $submit = fn (MonthlyReport $report) => Activity::withoutRecording(fn () => $report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now()])->save());
    $blockedBy = fn (string $month): string => __('monthly_reports.submit_previous_first', ['month' => CarbonImmutable::parse($month)->translatedFormat('F Y')]);

    expect($december->lines()->count())->toBe(0)
        ->and(mrlPeriods($row)->canSubmit($january))->toBe($blockedBy('2026-11-01'));

    $submit($november);
    expect(mrlPeriods($row)->canSubmit($january))->toBe($blockedBy('2026-12-01'));

    $submit($december);
    expect(mrlPeriods($row)->canSubmit($january))->toBeNull();
});

test('a backlog month nobody opened still blocks submitting the next month', function () {
    ['template' => $template, 'proposal' => $proposal] = mrlFixture();
    mrlLine($template, $proposal);

    // Generated after November started (a month opened or regenerated later), built for December only.
    $this->travelTo('2026-11-20 10:00:00');
    app(MonthlyReportGenerator::class)->generate($template, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2027-12-31'));
    $december = $template->monthlyReports()->whereDate('period', '2026-12-01')->sole();
    mrlBuild($december);

    // Thursday 31 December is December's last working day; November was never opened nor submitted.
    $this->travelTo('2026-12-31 09:00:00');

    expect($template->monthlyReports()->whereDate('period', '2026-11-01')->sole()->lines()->count())->toBe(0)
        ->and(MonthlyReportPeriods::for($template)->canSubmit($december))
        ->toBe(__('monthly_reports.submit_previous_first', ['month' => CarbonImmutable::parse('2026-11-01')->translatedFormat('F Y')]));
});

test('the Report Tracker, the deadline alerts and the overdue rule agree on a started month nobody opened', function () {
    $employeeId = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $preparer = userWithRole('Managers', $employeeId);
    ['template' => $template, 'proposal' => $proposal] = mrlFixture(responsibleEmployeeId: $employeeId);
    mrlLine($template, $proposal);
    $this->travelTo('2026-11-20 10:00:00');
    app(MonthlyReportGenerator::class)->generate($template, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2027-12-31'));
    $november = $template->monthlyReports()->whereDate('period', '2026-11-01')->sole();

    // November is due on Monday 7 December (five Monday–Friday days); on 10 December it is late, never opened.
    $this->travelTo('2026-12-10 09:00:00');
    ActiveReports::forget();
    $periods = MonthlyReportPeriods::for($template);

    $trackerOverdue = app(ActiveReports::class)->for($preparer)
        ->contains(fn ($row): bool => $row->periodKey === '2026-11' && $row->overdue);
    $alerted = array_map(fn (MonthlyReport $report): string => $report->period->format('Y-m'), $periods->openRequiredReports());

    expect($november->lines()->count())->toBe(0)
        ->and($trackerOverdue)->toBeTrue()
        ->and($alerted)->toContain('2026-11')
        ->and($periods->isOverdue($november))->toBeTrue();
});

test('a month has started from its first day', function () {
    ['row' => $row] = mrlFixture();
    $periods = mrlPeriods($row);

    expect($periods->hasStarted(CarbonImmutable::parse('2026-09-01')))->toBeTrue()
        ->and($periods->hasStarted(CarbonImmutable::parse('2026-10-01')))->toBeTrue()
        ->and($periods->hasStarted(CarbonImmutable::parse('2026-11-01')))->toBeFalse();
});

test('a month is due five working days after it ends, on the project\'s own working days', function () {
    ['row' => $row] = mrlFixture();
    $november = CarbonImmutable::parse('2026-11-01');

    expect(mrlPeriods($row)->dueDate($november)->toDateString())->toBe('2026-12-07');

    // A Saturday–Sunday project counts Dec 5, 6, 12, 13 and 19.
    Activity::withoutRecording(fn () => $row->forceFill(['working_days' => [6, 7]])->save());

    expect(mrlPeriods($row)->dueDate($november)->toDateString())->toBe('2026-12-19');
});

test('a responsible whose HR position is at another center than the template is flagged, never refused', function () {
    ['row' => $row, 'template' => $template] = mrlFixture();
    $cityId = insertHrCity();
    $ownCenter = insertHrCenter($cityId);
    $otherCenter = insertHrCenter($cityId, 'Other');
    insertHrContract($row->responsible_employee_id, insertHrPosition(insertHrDepartment(), centerId: $ownCenter));
    $atCenter = function (?int $centerId) use ($template, $row): ReportTemplate {
        $row->centers()->delete();

        if ($centerId !== null) {
            $row->centers()->create(['center_id' => $centerId]);
        }

        Activity::withoutRecording(fn () => $template->forceFill(['center_id' => $centerId])->save());

        return $template->fresh();
    };
    $preparers = app(MonthlyReportPreparers::class);

    expect($preparers->centerMismatch($atCenter($otherCenter)))->toBeTrue()
        ->and($preparers->centerMismatch($atCenter($ownCenter)))->toBeFalse()
        ->and($preparers->centerMismatch($atCenter(null)))->toBeFalse();
});

test('two templates at one place get their own lines and their own months (D-76)', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $first] = mrlFixture();
    $second = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->create([
        'city_id' => $first->city_id, 'program_id' => $first->program_id, 'center_id' => $first->center_id, 'city_wide' => $first->city_wide,
    ]));
    $second->proposals()->attach($proposal->id, ['joined_at' => now()]);
    $firstLine = mrlLine($first, $proposal);
    $secondLine = mrlLine($second, $proposal);
    $reportOf = fn (ReportTemplate $template): MonthlyReport => Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create([
        'report_template_id' => $template->id, 'period' => '2026-11-01',
    ]));
    $firstReport = $reportOf($first);
    $secondReport = $reportOf($second);

    mrlBuild($firstReport);
    mrlBuild($secondReport);

    $libraryOf = fn (ReportTemplateLine $line): int => $line->planIndicator->indicator->library_indicator_id;

    expect($firstReport->lines()->pluck('library_indicator_id')->all())->toBe([$libraryOf($firstLine)])
        ->and($secondReport->lines()->pluck('library_indicator_id')->all())->toBe([$libraryOf($secondLine)]);
});

test('sequencing is per template: an unsubmitted month of one template never blocks another at the same place (D-08)', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $first] = mrlFixture();
    $second = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->create([
        'city_id' => $first->city_id, 'program_id' => $first->program_id, 'center_id' => $first->center_id, 'city_wide' => $first->city_wide,
    ]));
    $second->proposals()->attach($proposal->id, ['joined_at' => now()]);
    mrlLine($first, $proposal);
    mrlLine($second, $proposal);
    $report = fn (ReportTemplate $template, string $month): MonthlyReport => Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create([
        'report_template_id' => $template->id, 'period' => $month,
    ]));
    mrlBuild($report($first, '2026-11-01'));
    mrlBuild($report($second, '2026-11-01'));
    mrlBuild($secondDecember = $report($second, '2026-12-01'));
    $secondNovember = MonthlyReport::query()->where('report_template_id', $second->id)->where('period', '2026-11-01')->sole();
    Activity::withoutRecording(fn () => $secondNovember->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now()])->save());
    $this->travelTo('2026-12-31 08:00:00');

    expect(MonthlyReportPeriods::for($second)->canSubmit($secondDecember))->toBeNull()
        ->and(MonthlyReportPeriods::for($first)->months())->toHaveCount(1);
});

test('join and confirm add shares only when the preparer refreshes a draft', function () {
    $fixture = placementFixture();
    $this->actingAs(mealManager());
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillForProposal($fixture['proposals'][0]);
    $template = ReportTemplate::query()->sole();
    app(ConfirmReportTemplate::class)->handle($template, $template->lines()->pluck('id')->all());
    $report = $template->monthlyReports()->where('period', '2026-01-01')->sole();
    app(MonthlyReportLineBuilder::class)->build($report);
    $prefiller->prefillForProposal($fixture['proposals'][1]);

    app(JoinReportTemplate::class)->handle($fixture['proposals'][1], $template, []);
    app(ConfirmReportTemplate::class)->handle($template, $template->lines()->where('status', 'pending')->pluck('id')->all());
    expect($report->lines()->sole()->shares()->count())->toBe(1);
    $this->actingAs(userWithRole('Managers', $fixture['responsibleId']));
    app(RefreshMonthlyReportLines::class)->handle($report, MonthlyReportStatus::Draft);

    expect($report->lines()->count())->toBe(1)
        ->and($report->lines()->sole()->shares()->count())->toBe(2);
});

test('a line retired this month is still due this month and before, when those months are built after the retirement', function () {
    ['template' => $template, 'proposal' => $proposal] = mrlFixture();
    $line = mrlLine($template, $proposal);
    $this->travelTo('2026-12-09 10:00:00');
    app(MonthlyReportGenerator::class)->generate($template, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2027-12-31'));

    $this->actingAs(mealManager());
    app(RetireReportTemplateLine::class)->handle($template, $line->id);
    $monthOf = fn (string $month): MonthlyReport => $template->monthlyReports()->whereDate('period', $month)->sole();

    expect($line->fresh()->effective_to->format('Y-m'))->toBe('2026-12')
        ->and(mrlBuild($monthOf('2026-11-01'))['lines'])->toBe(1)
        ->and(mrlBuild($monthOf('2026-12-01'))['lines'])->toBe(1)
        ->and(mrlBuild($monthOf('2027-01-01'))['lines'])->toBe(0);
});

test('in a shared program a share added by a refresh carries the figure already entered for the place', function () {
    ['row' => $row, 'proposal' => $first, 'template' => $template] = mrlFixture(DonorAttribution::Shared);
    $library = LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Monthly]);
    mrlLine($template, $first, $library);
    mrlBuild($report = mrlReport($row, '2026-12-01'));

    // The preparer enters 40 once: SaveMonthlyReportLines copies a shared entry to every share.
    $line = $report->lines()->sole();
    $line->forceFill(['value' => 40, 'note' => 'kept'])->save();
    $line->shares()->update(['value' => 40]);

    mrlLine($template, mrlProposal($row), $library);
    mrlBuild($report);

    $line = $report->lines()->with(['libraryIndicator', 'shares'])->sole();

    expect($line->shares)->toHaveCount(2)
        ->and($line->note)->toBe('kept')
        ->and(SubmitMonthlyReport::isFilled($line, DonorAttribution::Shared))->toBeTrue()
        ->and($line->shares->map(fn (MonthlyReportLineShare $share): ?float => $share->value === null ? null : (float) $share->value)->all())->toBe([40.0, 40.0]);
});

test('a fixed-ratio figure is recomputed on the new denominator a refresh brings', function (DonorAttribution $attribution, float $lineValue, array $shareValues) {
    ['row' => $row, 'proposal' => $first, 'template' => $template] = mrlFixture($attribution);
    $library = LibraryIndicator::factory()->percentage()->create(['frequency' => CollectionFrequency::Monthly]);
    mrlLine($template, $first, $library, ['fixed_denominator' => 100]);
    mrlBuild($report = mrlReport($row, '2026-12-01'));
    $line = $report->lines()->sole();
    $line->forceFill(['value' => 30, 'numerator' => 30, 'denominator' => 100])->save();
    $line->shares()->update(['value' => 30, 'numerator' => 30, 'denominator' => 100]);

    mrlLine($template, mrlProposal($row), $library, ['fixed_denominator' => 200]);
    mrlBuild($report);

    $line = $report->lines()->with('shares')->sole();

    expect((float) $line->value)->toBe($lineValue)
        ->and($line->shares->sortBy('id')->map(fn (MonthlyReportLineShare $share): ?float => $share->value === null ? null : (float) $share->value)->values()->all())->toBe($shareValues);
})->with([
    'shared: 30 of the highest denominator, 200, on every share' => [DonorAttribution::Shared, 15.0, [15.0, 15.0]],
    'split: the entered share keeps 30 of its own 100, the new one waits' => [DonorAttribution::Split, 30.0, [30.0, null]],
]);

test('a template line edit reaches the drafts already built: who enters it and its fixed denominator, never a submitted report', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    $library = LibraryIndicator::factory()->percentage()->create(['frequency' => CollectionFrequency::Monthly]);
    $templateLine = mrlLine($template, $proposal, $library, ['fixed_denominator' => 100, 'entered_by' => IndicatorCollector::ProjectTeam]);
    mrlBuild($submitted = mrlReport($row, '2026-11-01'));
    mrlBuild($draft = mrlReport($row, '2026-12-01'));
    Activity::withoutRecording(fn () => $submitted->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now()])->save());
    $draft->lines()->sole()->forceFill(['value' => 25, 'numerator' => 25, 'denominator' => 100])->save();
    $draft->lines()->sole()->shares()->update(['value' => 25, 'numerator' => 25, 'denominator' => 100]);
    $this->travelTo('2026-12-09 10:00:00');

    $this->actingAs(mealManager());
    app(SaveReportTemplateLine::class)->handle($template, $templateLine->id, [
        'schedule' => 'library_default',
        'entered_by' => IndicatorCollector::Meal->value,
        'fixed_denominator' => 250,
        'expected_updated_at' => $templateLine->fresh()->updated_at->toJSON(),
    ]);

    $draftLine = $draft->lines()->with('shares')->sole();
    $submittedLine = $submitted->lines()->with('shares')->sole();

    expect($draftLine->entered_by)->toBe(IndicatorCollector::Meal)
        ->and($draftLine->fixed_denominator)->toBe(250)
        ->and($draftLine->shares->sole()->fixed_denominator)->toBe(250)
        ->and((float) $draftLine->value)->toBe(10.0)
        ->and((float) $draftLine->shares->sole()->value)->toBe(10.0)
        ->and($submittedLine->entered_by)->toBe(IndicatorCollector::ProjectTeam)
        ->and($submittedLine->fixed_denominator)->toBe(100)
        ->and($submittedLine->shares->sole()->fixed_denominator)->toBe(100);
});

test('a fixed denominator lowered below the count a draft holds clears that count, so the report never sends more than 100%', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    $library = LibraryIndicator::factory()->percentage()->create(['frequency' => CollectionFrequency::Monthly]);
    $templateLine = mrlLine($template, $proposal, $library, ['fixed_denominator' => 100]);
    mrlBuild($draft = mrlReport($row, '2026-12-01'));
    $draft->lines()->sole()->forceFill(['value' => 80, 'numerator' => 80, 'denominator' => 100])->save();
    $draft->lines()->sole()->shares()->update(['value' => 80, 'numerator' => 80, 'denominator' => 100]);
    $this->travelTo('2026-12-09 10:00:00');

    $this->actingAs(mealManager());
    app(SaveReportTemplateLine::class)->handle($template, $templateLine->id, [
        'schedule' => 'library_default',
        'entered_by' => IndicatorCollector::ProjectTeam->value,
        'fixed_denominator' => 40,
        'expected_updated_at' => $templateLine->fresh()->updated_at->toJSON(),
    ]);

    $line = $draft->lines()->with(['shares', 'libraryIndicator'])->sole();

    expect($line->numerator)->toBeNull()
        ->and($line->value)->toBeNull()
        ->and($line->shares->sole()->numerator)->toBeNull()
        ->and(SubmitMonthlyReport::isFilled($line, DonorAttribution::Shared))->toBeFalse();
});

test('a refresh adds a new indicator without duplicating lines or wiping entered values', function () {
    $employeeId = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture(responsibleEmployeeId: $employeeId);
    mrlLine($template, $proposal);
    mrlBuild($december = mrlReport($row, '2026-12-01'));
    $line = $december->lines()->sole();
    $line->forceFill(['value' => 12, 'note' => 'kept'])->save();
    $line->shares()->update(['value' => 12]);

    mrlLine($template, $proposal);
    $this->actingAs(userWithRole('Managers', $employeeId));
    app(RefreshMonthlyReportLines::class)->handle($december, MonthlyReportStatus::Draft);
    app(RefreshMonthlyReportLines::class)->handle($december->fresh(), MonthlyReportStatus::Draft);

    $kept = $december->lines()->whereKey($line->id)->sole();

    expect($december->lines()->count())->toBe(2)
        ->and((float) $kept->value)->toBe(12.0)
        ->and($kept->note)->toBe('kept')
        ->and((float) $kept->shares()->sole()->value)->toBe(12.0);
});

test('an indicator added in December reaches December and later, never a month before its start', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = mrlFixture();
    mrlLine($template, $proposal);
    mrlLine($template, $proposal, attributes: ['effective_from' => '2026-12-01']);

    expect(mrlBuild(mrlReport($row, '2026-11-01'))['lines'])->toBe(1)
        ->and(mrlBuild(mrlReport($row, '2026-12-01'))['lines'])->toBe(2);
});

test('a target whose proposal ends mid-December still reaches December, and nothing after', function () {
    ['row' => $row, 'template' => $template] = mrlFixture();
    mrlLine($template, mrlProposal($row, '2026-11-01', '2027-12-15'));

    expect(mrlBuild(mrlReport($row, '2027-12-01'))['lines'])->toBe(1)
        ->and(mrlBuild(mrlReport($row, '2028-01-01'))['lines'])->toBe(0);
});
