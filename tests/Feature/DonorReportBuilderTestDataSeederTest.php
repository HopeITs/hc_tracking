<?php

use App\Enums\IndicatorMeasure;
use App\Enums\MonthlyReportStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Enums\QuestionResponder;
use App\Enums\ReportStatus;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Notifications\Alerts\NotificationSettings;
use App\Support\EmployeeProfile;
use Database\Seeders\DonorReportBuilderTestDataSeeder;

/*
| The online test data for the donor report builder (2026-12-10): each month
| runs the real road to Validated, the proposal-wide targets reach the
| center, an Approved proposal is activated, and a failure writes nothing.
*/

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    $this->city = insertHrCity('Latakia');
    $this->manager = mealManager();
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Araz', lastNameEn: 'Officer');
    $this->officer = userWithRole('MEAL', $this->officerEmployee);
    $this->filler = userWithRole('Public Relations', insertHrEmployee(firstNameEn: 'Antoine', lastNameEn: 'Filler'));
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
});

/**
 * A proposal with one center row, a confirmed template whose one monthly
 * count line reads a proposal-wide target, a center question, a MEAL
 * question and one required kind of supporting file.
 *
 * @param  array<string, mixed>  $proposal
 * @return array{proposal: Proposal, row: ProposalLocation, template: ReportTemplate, target: PlanIndicator}
 */
function builderSeedWorld(string $slug, array $proposal, string $rowState, int $cityId): array
{
    return Activity::withoutRecording(function () use ($slug, $proposal, $rowState, $cityId): array {
        $model = Proposal::factory()->create($proposal);
        $model->forceFill(['slug' => $slug])->saveQuietly();

        $owner = insertHrEmployee(firstNameEn: 'Owner', lastNameEn: $slug);
        userWithRole('Public Relations', $owner);
        $row = placeRowFrom(['program_id' => Program::factory()->create()->id, 'city_id' => $cityId, 'user_id' => $owner], $rowState, $model);

        $template = ReportTemplate::factory()->confirmed()->forPlace($row->place(), $model)->create();
        ReportTemplateFiller::factory()->main()->create(['report_template_id' => $template->id, 'user_id' => test()->filler->id]);

        $library = LibraryIndicator::factory()->create(['measure' => IndicatorMeasure::Numeric]);
        $indicator = Indicator::factory()->create(['library_indicator_id' => $library->id, 'measure' => IndicatorMeasure::Numeric]);
        $target = PlanIndicator::factory()->forProposal($model)->create(['indicator_id' => $indicator->id]);
        ReportTemplateLine::factory()->confirmed()->monthly()->create([
            'report_template_id' => $template->id,
            'plan_indicator_id' => $target->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2027-12-31',
        ]);

        ReportTemplateQuestion::factory()->create(['report_template_id' => $template->id, 'answered_by' => QuestionResponder::Meal]);
        ReportTemplateQuestion::factory()->create(['report_template_id' => $template->id]);
        $template->requiredFileTypes()->attach(EvidenceType::factory()->create(), ['is_required' => true]);

        return ['proposal' => $model, 'row' => $row, 'template' => $template, 'target' => $target];
    });
}

/**
 * Run the seeder the way the server does (db:seed), with this plan in place
 * of the online one, answering its confirmation.
 *
 * @param  array<string, array{months: list<string>, grant_start: string|null}>  $plan
 */
function runBuilderSeeder(array $plan, string $answer = 'yes'): void
{
    $seeder = new DonorReportBuilderTestDataSeeder;
    $seeder->plan = $plan;
    app()->instance(DonorReportBuilderTestDataSeeder::class, $seeder);

    test()->artisan('db:seed', ['--class' => DonorReportBuilderTestDataSeeder::class])
        ->expectsConfirmation('Fill and approve these monthly reports?', $answer)
        ->run();
}

/**
 * @return array<string, MonthlyReport> keyed by "Y-m"
 */
function seededReports(ReportTemplate $template): array
{
    return MonthlyReport::query()->where('report_template_id', $template->id)->orderBy('period')->get()
        ->keyBy(fn (MonthlyReport $report): string => $report->period->format('Y-m'))->all();
}

test('an active proposal gets December and January validated, with its target moved to the center', function () {
    $world = builderSeedWorld('latakia-test', [
        'status' => ProposalStatus::Active,
        'planned_date_begin' => '2026-11-01',
        'planned_date_end' => '2027-11-30',
        'actual_date_begin' => '2026-11-01',
        'actual_date_end' => '2027-11-30',
    ], 'active', $this->city);

    runBuilderSeeder(['latakia-test' => ['months' => ['2026-12', '2027-01'], 'grant_start' => null]]);

    $reports = seededReports($world['template']);
    $target = $world['target']->fresh();

    expect(array_keys($reports))->toBe(['2026-12', '2027-01'])
        ->and($target->proposal_location_id)->toBe($world['row']->id)
        ->and($target->city_id)->toBe($this->city)
        ->and(now()->toDateTimeString())->toBe('2026-12-10 09:00:00');

    foreach (['2026-12' => 10, '2027-01' => 20] as $month => $value) {
        $report = $reports[$month];

        expect($report->status)->toBe(MonthlyReportStatus::Validated)
            ->and($report->submitted_by)->toBe($this->filler->id)
            ->and($report->officer_approved_by)->toBe($this->officer->id)
            ->and($report->validated_by)->toBe($this->manager->id)
            ->and((float) $report->lines()->value('value'))->toBe((float) $value)
            ->and($report->answers()->whereNotNull('answer')->count())->toBe(2)
            ->and($report->files()->count())->toBe(1)
            ->and(Report::query()->where('monthly_report_id', $report->id)->get()->map(fn (Report $mirror): string => $mirror->status->value)->unique()->values()->all())->toBe([ReportStatus::Approved->value]);
    }
});

test('an approved proposal is activated from 1 October and gets three months validated', function () {
    $world = builderSeedWorld('aleppo-test', [
        'status' => ProposalStatus::Approved,
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
        'actual_date_begin' => '2026-01-01',
        'actual_date_end' => '2026-12-31',
    ], 'approved', $this->city);

    runBuilderSeeder(['aleppo-test' => ['months' => ['2026-10', '2026-11', '2026-12'], 'grant_start' => '2026-10-01']]);

    $proposal = $world['proposal']->fresh();
    $reports = seededReports($world['template']);

    expect($proposal->status)->toBe(ProposalStatus::Active)
        ->and($proposal->actual_date_begin->toDateString())->toBe('2026-10-01')
        ->and($world['row']->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(array_keys($reports))->toBe(['2026-10', '2026-11', '2026-12']);

    foreach (['2026-10' => 10, '2026-11' => 20, '2026-12' => 30] as $month => $value) {
        expect($reports[$month]->status)->toBe(MonthlyReportStatus::Validated)
            ->and((float) $reports[$month]->lines()->value('value'))->toBe((float) $value);
    }
});

test('an approved proposal held back by a waiting second center: that center is archived and the proposal goes active', function () {
    $world = builderSeedWorld('aleppo-online-test', [
        'status' => ProposalStatus::Approved,
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
        'actual_date_begin' => '2026-01-01',
        'actual_date_end' => '2026-12-31',
    ], 'active', $this->city);
    $waiting = placeRowFrom(['program_id' => $world['row']->program_id, 'city_id' => insertHrCity('Tartus')], 'approved', $world['proposal']);

    runBuilderSeeder(['aleppo-online-test' => ['months' => ['2026-10', '2026-11', '2026-12'], 'grant_start' => '2026-10-01']]);

    $reports = seededReports($world['template']);

    expect($world['proposal']->fresh()->status)->toBe(ProposalStatus::Active)
        ->and($world['proposal']->fresh()->actual_date_begin->toDateString())->toBe('2026-10-01')
        ->and($waiting->fresh()->status)->toBe(ProjectStatus::Archived)
        ->and($world['row']->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(array_keys($reports))->toBe(['2026-10', '2026-11', '2026-12'])
        ->and(collect($reports)->every(fn (MonthlyReport $report): bool => $report->status === MonthlyReportStatus::Validated))->toBeTrue();
});

test('with the MEAL Manager slot empty, the last person who gave a final approval gives it', function () {
    app(NotificationSettings::class)->save(['proposal_default_reviewers' => [
        'meal_manager' => null, 'finance_manager' => null, 'fundraising_manager' => null, 'ceo' => null,
    ]]);
    EmployeeProfile::forgetRememberedLookup();
    $lastApprover = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Rami', lastNameEn: 'Approver'));
    $world = builderSeedWorld('vacant-slot-test', [
        'status' => ProposalStatus::Active,
        'planned_date_begin' => '2026-11-01',
        'planned_date_end' => '2027-11-30',
        'actual_date_begin' => '2026-11-01',
        'actual_date_end' => '2027-11-30',
    ], 'active', $this->city);
    Activity::withoutRecording(fn () => MonthlyReport::factory()->create([
        'report_template_id' => $world['template']->id,
        'period' => '2026-11-01',
        'status' => MonthlyReportStatus::Validated,
        'validated_at' => '2026-12-05 10:00:00',
        'validated_by' => $lastApprover->id,
    ]));

    runBuilderSeeder(['vacant-slot-test' => ['months' => ['2026-12'], 'grant_start' => null]]);

    $december = seededReports($world['template'])['2026-12'];

    expect($december->status)->toBe(MonthlyReportStatus::Validated)
        ->and($december->officer_approved_by)->toBe($this->officer->id)
        ->and($december->validated_by)->toBe($lastApprover->id);
});

test('answering no at the prompt writes nothing', function () {
    $world = builderSeedWorld('declined-test', [
        'status' => ProposalStatus::Active,
        'planned_date_begin' => '2026-11-01',
        'planned_date_end' => '2027-11-30',
        'actual_date_begin' => '2026-11-01',
        'actual_date_end' => '2027-11-30',
    ], 'active', $this->city);

    runBuilderSeeder(['declined-test' => ['months' => ['2026-12'], 'grant_start' => null]], 'no');

    expect($world['target']->fresh()->proposal_location_id)->toBeNull()
        ->and(MonthlyReport::query()->where('report_template_id', $world['template']->id)->exists())->toBeFalse();
});

test('a place with no MEAL officer stops the run and writes nothing', function () {
    $world = builderSeedWorld('no-officer-test', [
        'status' => ProposalStatus::Active,
        'planned_date_begin' => '2026-11-01',
        'planned_date_end' => '2027-11-30',
        'actual_date_begin' => '2026-11-01',
        'actual_date_end' => '2027-11-30',
    ], 'active', insertHrCity('Homs'));

    expect(fn () => runBuilderSeeder(['no-officer-test' => ['months' => ['2026-11'], 'grant_start' => null]]))
        ->toThrow(RuntimeException::class, 'MEAL officer');

    expect($world['target']->fresh()->proposal_location_id)->toBeNull()
        ->and(MonthlyReport::query()->where('report_template_id', $world['template']->id)->exists())->toBeFalse()
        ->and(now()->toDateTimeString())->toBe('2026-12-10 09:00:00');
});
