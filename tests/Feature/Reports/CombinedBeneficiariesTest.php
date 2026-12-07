<?php

use App\Enums\BeneficiaryKind;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Support\Reporting\ExtractionFilter;
use App\Support\Reporting\ReportExtraction;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Livewire\invade;

/*
| Task 3.1: who opens the combined reports (reports.combined), program
| managers seeing only their own program, and the beneficiaries / people
| reached totals read through ReportExtraction. Ratios stay pooled
| (Σ numerator ÷ Σ denominator), which already weighs by beneficiaries.
*/

beforeEach(function () {
    $this->travelTo('2026-11-15 10:00:00');

    Activity::withoutRecording(function (): void {
        $aleppo = insertHrCity('Aleppo');
        $homs = insertHrCity('Homs', 'حمص');
        $employee = insertHrEmployee($aleppo);
        $programA = Program::factory()->create(['manager_id' => $employee]);
        $programB = Program::factory()->create(['manager_id' => insertHrEmployee($homs)]);
        $centerA = insertHrCenter($aleppo, 'Center A');
        $centerB = insertHrCenter($homs, 'Center B');
        $library = LibraryIndicator::factory()->create();
        $proposal = Proposal::factory()->create(['status' => ProposalStatus::Active, 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31']);

        $places = [new ReportPlace($aleppo, $programA->id, $centerA, false), new ReportPlace($homs, $programB->id, $centerB, false)];
        $templates = [];

        foreach ($places as $place) {
            $templates[] = ReportTemplate::factory()->confirmed()->forPlace($place, $proposal)->create();
            PlanIndicator::factory()->forProposal($proposal)->create([
                'indicator_id' => Indicator::factory()->create(['library_indicator_id' => $library->id, 'measure' => $library->measure])->id,
                'target' => '50',
                'city_id' => $place->cityId,
                'program_id' => $place->programId,
                'center_id' => $place->centerId,
                'city_wide' => false,
            ]);
        }

        $this->cb = compact('employee', 'programA', 'programB', 'centerA', 'centerB', 'proposal', 'templates', 'places');
    });
});

function cbReport(ReportTemplate $template, string $period, string $state, int $completed, int $reached, int $disabled = 0): MonthlyReport
{
    return Activity::withoutRecording(function () use ($template, $period, $state, $completed, $reached, $disabled): MonthlyReport {
        $report = MonthlyReport::factory()->{$state}()->create(['report_template_id' => $template->id, 'period' => $period]);
        MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Completed, 'male' => $completed, 'female' => $completed * 2, 'with_disability' => $disabled]);
        MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Reached, 'male' => $reached, 'female' => $reached * 2, 'with_disability' => $disabled]);

        return $report;
    });
}

test('MEAL, General Manager, Public Relations roles and Managers open the matrix; others are refused', function (string $role, bool $allowed) {
    $response = $this->actingAs(userWithRole($role))->get(route('reports.monthly-matrix'));

    $allowed ? $response->assertOk() : $response->assertForbidden();
})->with([
    ['MEAL', true], ['General Manager', true], ['Public Relations Manager', true], ['Public Relations', true], ['Managers', true],
    ['Team Member', false], ['Financial', false], ['Media Team', false],
]);

test('exporting the matrix needs reports.combined', function () {
    Livewire::actingAs(userWithRole('Team Member'))->test('pages::reports.monthly-matrix')->call('exportCsv')->assertForbidden();
});

test('a program manager sees only the programs they manage, a MEAL user sees both', function () {
    $manager = userWithRole('Managers', $this->cb['employee']);
    $rows = fn ($user) => collect(Livewire::actingAs($user)->test('pages::reports.monthly-matrix', ['from' => '2026-01', 'to' => '2026-11'])->instance()->matrix['rows']);

    expect($rows($manager))->toHaveCount(1)
        ->and($rows($manager)->first()['place_key'])->toBe($this->cb['places'][0]->key())
        ->and($rows(userWithRole('MEAL')))->toHaveCount(2);

    $page = Livewire::actingAs($manager)->test('pages::reports.monthly-matrix', ['program' => (string) $this->cb['programB']->id, 'from' => '2026-01', 'to' => '2026-11']);

    expect($page->instance()->matrix['rows'])->toBe([]);
});

test('a manager with no program sees nothing', function () {
    $manager = userWithRole('Managers', insertHrEmployee());

    expect(Livewire::actingAs($manager)->test('pages::reports.monthly-matrix', ['from' => '2026-01', 'to' => '2026-11'])->instance()->matrix['rows'])->toBe([]);
});

test('beneficiary totals count validated reports only, per place and overall', function () {
    [$a, $b] = $this->cb['templates'];
    cbReport($a, '2026-10-01', 'validated', 10, 20, 3);
    cbReport($a, '2026-09-01', 'validated', 1, 2, 1);
    cbReport($b, '2026-10-01', 'validated', 5, 7, 2);
    cbReport($b, '2026-09-01', 'submitted', 100, 100);
    cbReport($b, '2026-08-01', 'validated', 50, 50);

    $filter = new ExtractionFilter(from: CarbonImmutable::parse('2026-09-01'), to: CarbonImmutable::parse('2026-10-01'));
    $extraction = ReportExtraction::for($filter);
    $overall = $extraction->beneficiaryTotals();

    expect($overall['completed'])->toBe(['male' => 16, 'female' => 32, 'total' => 48, 'with_disability' => 6])
        ->and($overall['reached'])->toBe(['male' => 29, 'female' => 58, 'total' => 87, 'with_disability' => 6]);

    $byPlace = $extraction->beneficiaryTotalsByPlace();

    expect($byPlace[$this->cb['places'][0]->key()]['completed']['total'])->toBe(33)
        ->and($byPlace[$this->cb['places'][1]->key()]['reached']['total'])->toBe(21);
});

test('beneficiary totals respect the place filter and a filtered-out center adds nothing', function () {
    [$a, $b] = $this->cb['templates'];
    cbReport($a, '2026-10-01', 'validated', 10, 20);
    cbReport($b, '2026-10-01', 'validated', 5, 7);

    $filter = new ExtractionFilter(centerId: $this->cb['centerB'], from: CarbonImmutable::parse('2026-10-01'), to: CarbonImmutable::parse('2026-10-01'));
    $totals = ReportExtraction::for($filter)->beneficiaryTotals();

    expect($totals['completed']['total'])->toBe(15)->and($totals['reached']['total'])->toBe(21);

    $restricted = new ExtractionFilter(from: CarbonImmutable::parse('2026-10-01'), to: CarbonImmutable::parse('2026-10-01'), programIds: [$this->cb['programA']->id]);

    expect(ReportExtraction::for($restricted)->beneficiaryTotals()['completed']['total'])->toBe(30);
});

test('with a proposal filter the totals are listed per proposal', function () {
    [$a] = $this->cb['templates'];
    cbReport($a, '2026-10-01', 'validated', 10, 20);

    $filter = new ExtractionFilter(proposalId: $this->cb['proposal']->id, from: CarbonImmutable::parse('2026-10-01'), to: CarbonImmutable::parse('2026-10-01'));
    $byProposal = ReportExtraction::for($filter)->beneficiaryTotalsByProposal();

    expect($byProposal)->toHaveKey($this->cb['proposal']->id)
        ->and($byProposal[$this->cb['proposal']->id]['reached']['total'])->toBe(60);
});

test('the matrix shows the totals per group and the weighted-average note', function () {
    cbReport($this->cb['templates'][0], '2026-10-01', 'validated', 10, 20, 3);

    $page = Livewire::actingAs(userWithRole('MEAL'))->test('pages::reports.monthly-matrix', ['from' => '2026-01', 'to' => '2026-11'])
        ->assertSeeHtml('data-matrix-beneficiaries')
        ->assertSee(__('reports.matrix.beneficiaries_total'))
        ->assertSee(__('reports.matrix.people_reached_total'))
        ->assertSee('Center A')
        ->assertSee(__('reports.matrix.pooled_note'));

    expect(__('reports.matrix.pooled_note'))->toBe('Percentages combine every center’s numerator and denominator, so bigger centers weigh more.');

    app()->setLocale('ar');
    expect(__('reports.matrix.pooled_note'))->toBe('تجمع النسب بسط ومقام كل مركز، فيكون للمراكز الأكبر وزن أكبر.');
    expect($page->instance()->beneficiaryGroups)->not->toBeEmpty();
});

function cbExtraProposal(ReportTemplate $template, bool $payroll = false): Proposal
{
    return Activity::withoutRecording(function () use ($template, $payroll): Proposal {
        $factory = $payroll ? Proposal::factory()->payroll() : Proposal::factory();
        $proposal = $factory->create(['status' => ProposalStatus::Active, 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31']);
        $template->proposals()->attach($proposal, ['joined_at' => now()]);

        return $proposal;
    });
}

test('a program manager cannot reach another program through a proposal, a donor, a center or mine', function () {
    [, $b] = $this->cb['templates'];
    $foreign = cbExtraProposal($b);
    DB::table('plan_indicators')->where('city_id', $this->cb['places'][1]->cityId)->update(['source_id' => $foreign->id]);
    $manager = userWithRole('Managers', $this->cb['employee']);
    $window = ['from' => '2026-01', 'to' => '2026-11'];

    $page = Livewire::actingAs($manager)->test('pages::reports.monthly-matrix', $window);
    expect($page->instance()->proposalOptions->pluck('id')->all())->not->toContain($foreign->id)
        ->and($page->instance()->donorOptions->pluck('id')->all())->not->toContain($foreign->donor_id);

    foreach ([['proposal' => (string) $foreign->id], ['donor' => (string) $foreign->donor_id], ['center' => 'c'.$this->cb['centerB']], ['mine' => true]] as $filter) {
        $instance = Livewire::actingAs($manager)->test('pages::reports.monthly-matrix', [...$window, ...$filter])->instance();

        expect(collect($instance->matrix['rows'])->pluck('place_key')->unique()->all())->each->toBe($this->cb['places'][0]->key());
    }

    $withForeign = Livewire::actingAs($manager)->test('pages::reports.monthly-matrix', [...$window, 'proposal' => (string) $foreign->id])->instance();
    expect($withForeign->resolvedFilters['proposal'])->toBeNull()->and($withForeign->hasWholeGrant)->toBeFalse();
});

test('the page totals and the export of a program manager leave out the other program', function () {
    [$a, $b] = $this->cb['templates'];
    cbReport($a, '2026-10-01', 'validated', 10, 20);
    cbReport($b, '2026-10-01', 'validated', 5, 7);
    $window = ['from' => '2026-10', 'to' => '2026-10'];

    $manager = Livewire::actingAs(userWithRole('Managers', $this->cb['employee']))->test('pages::reports.monthly-matrix', $window)->instance();
    $meal = Livewire::actingAs(userWithRole('MEAL'))->test('pages::reports.monthly-matrix', $window)->instance();

    expect($manager->beneficiaryGroups['overall']['completed']['total'])->toBe(30)
        ->and($manager->beneficiaryGroups['groups'])->toHaveCount(1)
        ->and($meal->beneficiaryGroups['overall']['completed']['total'])->toBe(45);

    $cells = json_encode(invade($manager)->exportTable()['rows'], JSON_UNESCAPED_UNICODE);
    expect($cells)->toContain('Center A')->not->toContain('Center B');
});

test('a template shared by two proposals counts in full for each proposal and once overall; payroll proposals are left out', function () {
    [$a] = $this->cb['templates'];
    $second = cbExtraProposal($a);
    $payroll = cbExtraProposal($a, payroll: true);
    cbReport($a, '2026-10-01', 'validated', 10, 20);

    $extraction = ReportExtraction::for(new ExtractionFilter(from: CarbonImmutable::parse('2026-10-01'), to: CarbonImmutable::parse('2026-10-01')));
    $byProposal = $extraction->beneficiaryTotalsByProposal();

    expect($byProposal[$this->cb['proposal']->id]['completed']['total'])->toBe(30)
        ->and($byProposal[$second->id]['completed']['total'])->toBe(30)
        ->and($byProposal)->not->toHaveKey($payroll->id)
        ->and($extraction->beneficiaryTotals()['completed']['total'])->toBe(30);
});

test('a center running two programs shows two groups, each labelled with its program', function () {
    $second = Program::factory()->create(['name_en' => 'Second Program']);
    $first = $this->cb['programA'];
    $place = new ReportPlace($this->cb['places'][0]->cityId, $second->id, $this->cb['places'][0]->centerId, false);

    $other = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($place, $this->cb['proposal'])->create());
    cbReport($this->cb['templates'][0], '2026-10-01', 'validated', 10, 20);
    cbReport($other, '2026-10-01', 'validated', 5, 7);

    $labels = collect(Livewire::actingAs(userWithRole('MEAL'))->test('pages::reports.monthly-matrix', ['from' => '2026-01', 'to' => '2026-11'])->instance()->beneficiaryGroups['groups'])->pluck('label')->all();

    expect($labels)->toHaveCount(2)
        ->and($labels)->toContain($first->name.' · Center A · Aleppo')
        ->and($labels)->toContain('Second Program · Center A · Aleppo');
});
