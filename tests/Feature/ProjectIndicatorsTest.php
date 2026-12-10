<?php

use App\Actions\Targets\ScopeIndicatorToLocation;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\AnnualPlan;
use App\Models\Indicator;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->meal = mealManager();
    $this->actingAs($this->meal);

    $this->program = Program::factory()->create();
    // Y-16, D-93: the tab reads the ONE proposal behind the row, so the
    // framework hangs off that one rather than a pivot-linked extra.
    $this->row = placeRowFrom(['program_id' => $this->program->id]);
    $this->project = $this->row;
    $this->proposal = $this->row->proposal;
    DB::table('proposals')->where('id', $this->proposal->id)->update(['name' => 'Winter WASH Response']);
    $this->proposal->refresh();

    $proposalNode = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id, 'proposal_id' => $this->proposal->id]);
    $this->proposalIndicator = Indicator::factory()->create(['result_id' => $proposalNode->id, 'name' => 'Latrines rehabilitated']);

    $this->programNode = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id]);
    $this->programIndicator = Indicator::factory()->create(['result_id' => $this->programNode->id, 'name' => 'Hygiene sessions held']);
});

function projectTargetsTab(User $user, ProposalLocation $project): Testable
{
    return Livewire::actingAs($user)->test('pages::projects.show', ['project' => $project->slug])->set('tab', 'targets');
}

function scopeIndicator(ProposalLocation $project, Indicator $indicator): Indicator
{
    // Y-16: the page scopes an indicator to the row now.
    return app(ScopeIndicatorToLocation::class)->handle($project, $indicator->id);
}

test('the targets tab lists the indicators of its proposals and of its program framework', function () {
    $otherProgramIndicator = Indicator::factory()->create([
        'result_id' => Result::factory()->create(['type' => ResultType::Output, 'program_id' => Program::factory()->create()->id])->id,
        'name' => 'Seeds distributed',
    ]);
    $elsewhere = Indicator::factory()->create([
        'result_id' => $this->programNode->id,
        'proposal_location_id' => placeRowFrom(['program_id' => $this->program->id])->id,
        'name' => 'Pumps repaired elsewhere',
    ]);

    projectTargetsTab($this->meal, $this->project)
        ->assertSee(__('projects.project_indicators'))
        ->assertSeeInOrder(['Winter WASH Response', 'Latrines rehabilitated'])
        ->assertSee([__('projects.program_framework'), 'Hygiene sessions held'])
        ->assertDontSee(['Seeds distributed', 'Pumps repaired elsewhere'])
        ->assertSeeHtml('data-scope-indicator="'.$this->programIndicator->id.'"')
        ->assertDontSeeHtml('data-scope-indicator="'.$this->proposalIndicator->id.'"');

    expect($otherProgramIndicator->exists && $elsewhere->exists)->toBeTrue();
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('MEAL scopes a program-framework indicator to the row and it is logged', function () {
    projectTargetsTab($this->meal, $this->project)
        ->call('scopeIndicator', $this->programIndicator->id)
        ->assertHasNoErrors()
        ->assertSee(__('projects.indicator_scoped_here'));

    // Y-16, D-93: the scope is the row's; project_id is left as it was.
    expect(DB::table('indicators')->where('id', $this->programIndicator->id)->value('proposal_location_id'))->toBe($this->row->id)
        ->and(Activity::query()->where('subject_type', 'indicator')->where('subject_id', $this->programIndicator->id)->exists())->toBeTrue();
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('a project outside the result program is refused', function () {
    $outsider = placeRowFrom(['program_id' => Program::factory()->create()->id]);

    expect(fn () => scopeIndicator($outsider, $this->programIndicator))->toThrow(ValidationException::class);
    expect(DB::table('indicators')->where('id', $this->programIndicator->id)->value('proposal_location_id'))->toBeNull();
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('a proposal-framework indicator cannot be scoped from the project page', function () {
    expect(fn () => scopeIndicator($this->project, $this->proposalIndicator))->toThrow(ModelNotFoundException::class);
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('scoping that would strand a target on another project is refused', function () {
    $sibling = placeRowFrom(['program_id' => $this->program->id]);
    PlanIndicator::factory()->create(['indicator_id' => $this->programIndicator->id, 'proposal_location_id' => $sibling->id, 'source_type' => 'annual_plan', 'source_id' => insertAnnualPlanFor($this->program)]);

    try {
        scopeIndicator($this->project, $this->programIndicator);
        $this->fail('The scope was not refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('indicator');
    }

    expect(DB::table('indicators')->where('id', $this->programIndicator->id)->value('proposal_location_id'))->toBeNull();
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('users without indicator rights see no scope button and are refused', function (string $role) {
    $user = User::factory()->role($role)->create();

    projectTargetsTab($user, $this->project)
        ->assertSee('Hygiene sessions held')
        ->assertDontSeeHtml('data-scope-indicator=');

    projectTargetsTab($user, $this->project)
        ->call('scopeIndicator', $this->programIndicator->id)
        ->assertForbidden();

    expect(DB::table('indicators')->where('id', $this->programIndicator->id)->value('proposal_location_id'))->toBeNull();
})->with(['Public Relations Manager', 'Financial'])->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('the targets tab offers a New indicator link to the indicator directory scoped to this project', function () {
    projectTargetsTab($this->meal, $this->project)
        ->assertSeeHtml('data-new-indicator')
        ->assertSeeHtml('href="'.e(route('results.index', ['newIndicator' => 1, 'location' => $this->row->id])).'"')
        ->assertSee(__('projects.new_indicator'));
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

test('users without indicators.create see no New indicator link', function () {
    projectTargetsTab(User::factory()->role('Financial')->create(), $this->project)
        ->assertSee(__('projects.project_indicators'))
        ->assertDontSeeHtml('data-new-indicator');
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s targets tab and scoping an indicator to a center are dropped (decision 8; ScopeIndicatorToLocation is deleted)');

function insertAnnualPlanFor(Program $program): int
{
    return AnnualPlan::factory()->create(['program_id' => $program->id])->id;
}
