<?php

use App\Enums\ResultType;
use App\Models\ActivitySchedule;
use App\Models\AnnualPlan;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\LocationActivityStatus;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\Result;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->viewer = User::factory()->role('Public Relations Manager')->create();

    $this->program = Program::factory()->create();
    $this->proposal = Proposal::factory()->create(['name' => 'Water Access Proposal', 'requested_budget' => 987654.32]);

    $cityId = insertHrCity('Idlib', 'إدلب');
    // A place of the proposal at an HR center (Y-18).
    $this->centerA = ProposalLocation::factory()->create(['proposal_id' => $this->proposal->id, 'program_id' => $this->program->id, 'city_id' => $cityId, 'city_wide' => false, 'target_beneficiaries' => 180]);
    $this->centerA->centers()->create(['center_id' => insertHrCenter($cityId, 'Hope Center Sarmada', 'مركز الأمل سرمدا')]);
});

function chainNode(?Proposal $proposal, ResultType $type, ?Result $parent = null, ?int $programId = null, ?string $statement = null): Result
{
    return Result::factory()->type($type)->create([
        'proposal_id' => $proposal?->id,
        'program_id' => $parent?->program_id ?? $programId,
        'parent_id' => $parent?->id,
        'statement' => $statement ?? fake()->unique()->sentence(),
    ]);
}

function chainIndicator(Result $result, ?string $name = null): Indicator
{
    $name ??= fake()->unique()->words(3, true);
    $entry = LibraryIndicator::factory()->create(['program_id' => null, 'name_ar' => $name, 'name_en' => $name]);

    return Indicator::factory()->create([
        'result_id' => $result->id,
        'library_indicator_id' => $entry->id,
        'code' => $entry->code,
        'name' => $entry->name_ar,
        'measure' => 'numeric',
    ]);
}

function chainTarget(Indicator $indicator, $source, ?ProposalLocation $row, float $target): PlanIndicator
{
    // Y-16 (D-93): a proposal's target is committed at a place; an annual
    // plan's carries none (D-44). Stated here rather than left to the
    // factory, so every target of a run is shaped the same way.
    $fromPlan = $source instanceof AnnualPlan;

    return PlanIndicator::factory()->create([
        'source_type' => $fromPlan ? 'annual_plan' : 'proposal',
        'source_id' => $source->id,
        'indicator_id' => $indicator->id,
        'proposal_location_id' => $fromPlan || $row === null ? null : $row->id,
        ...($fromPlan && $row !== null ? PlanIndicator::placeColumnsForRow($row) : []),
        'target' => $target,
    ]);
}

test('the chain reads a flat number of queries for 3 or 30 nodes', function (string $page) {
    $plan = AnnualPlan::factory()->create(['program_id' => $this->program->id, 'year' => 2026]);
    $programImpact = chainNode(null, ResultType::Impact, programId: $this->program->id);
    $proposalImpact = chainNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $proposalImpact->forceFill(['contributes_to_result_id' => $programImpact->id])->saveQuietly();

    $report = MonthlyReport::factory()->validated()->create(['report_template_id' => templateAtRow($this->centerA)->id]);
    $seed = function (int $branches) use ($plan, $programImpact, $proposalImpact, $report): void {
        foreach (range(1, $branches) as $index) {
            foreach ([[$this->proposal, $proposalImpact, $this->proposal], [null, $programImpact, $plan]] as [$proposal, $root, $source]) {
                $outcome = chainNode($proposal, ResultType::Outcome, $root);
                $activity = chainNode($proposal, ResultType::Activity, chainNode($proposal, ResultType::Output, $outcome));
                $target = chainTarget(chainIndicator($outcome), $source, $this->centerA, 10);
                Report::factory()->approved()->create(['plan_indicator_id' => $target->id, 'value' => 4]);
                LocationActivityStatus::factory()->create(['proposal_location_id' => $this->centerA->id, 'result_id' => $activity->id, 'monthly_report_id' => $report->id]);
                ActivitySchedule::factory()->create(['result_id' => $activity->id, 'month' => '2026-03-01']);
            }
        }
    };

    $render = fn (): Testable => match ($page) {
        'program' => Livewire::actingAs($this->viewer)->test('pages::programs.show', ['program' => $this->program])->set('tab', 'results'),
        'annual plan' => Livewire::actingAs($this->viewer)->test('pages::annual-plans.show', ['annualPlan' => $plan]),
    };

    $countQueries = function () use ($render): array {
        $render();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $render();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $queries;
    };

    $seed(1);
    $small = $countQueries();
    $seed(9);
    $large = $countQueries();

    expect(count($large))->toBe(count($small))
        ->and(collect($large)->filter(fn (string $sql): bool => str_contains($sql, 'amount') || str_contains($sql, 'budget'))->all())->toBe([]);
})->with(['program', 'annual plan']);

test('proposal and donor names render as text without links for a user without proposals.view', function () {
    $programImpact = chainNode(null, ResultType::Impact, programId: $this->program->id, statement: 'Program impact.');
    $proposalImpact = chainNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $proposalImpact->forceFill(['contributes_to_result_id' => $programImpact->id])->saveQuietly();
    $donorName = $this->proposal->donor->name;
    $meal = User::factory()->role('MEAL')->create();
    Livewire::actingAs($meal)->test('pages::programs.show', ['program' => $this->program])->set('tab', 'results')
        ->assertSee('Water Access Proposal')
        ->assertSee($donorName)
        ->assertDontSeeHtml(route('proposals.show', $this->proposal))
        ->assertDontSeeHtml(route('donors.show', $this->proposal->donor))
        ->assertDontSee('987,654')
        ->assertDontSee('987654');

    Livewire::actingAs($this->viewer)->test('pages::programs.show', ['program' => $this->program])->set('tab', 'results')
        ->assertSeeHtml(route('proposals.show', $this->proposal))
        ->assertSeeHtml(route('donors.show', $this->proposal->donor));
});
