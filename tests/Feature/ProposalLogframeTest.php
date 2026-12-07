<?php

use App\Actions\Proposals\SyncLogframeTask;
use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\Indicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\ProposalStatusNote;
use App\Models\Result;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->program = Program::factory()->create();
    $this->proposal = logframeProposal($this->program);
});

/**
 * A proposal linked to one project in each of the given programs.
 */
function logframeProposal(Program ...$programs): Proposal
{
    $proposal = Proposal::factory()->create();

    foreach ($programs as $program) {
        placeRowFrom(['program_id' => $program->id], proposal: $proposal);
    }

    return $proposal;
}

/**
 * The logframe tab of the given proposal, as the given user.
 */
function logframeTab(User $user, Proposal $proposal): Testable
{
    return Livewire::actingAs($user)->test('proposals.logframe', ['proposalId' => $proposal->id]);
}

/**
 * A result in the proposal's framework, stored straight through the factory.
 */
function logframeNode(Proposal $proposal, ResultType $type, ?Result $parent = null, ?int $programId = null): Result
{
    return Result::factory()->type($type)->create([
        'proposal_id' => $proposal->id,
        'parent_id' => $parent?->id,
        'program_id' => $parent?->program_id ?? $programId,
    ]);
}

test('MEAL can record a measurement in the proposal logframe when there is no report line', function () {
    $result = logframeNode($this->proposal, ResultType::Output);
    $indicator = Indicator::factory()->for($result)->create();
    $meal = mealManager();

    logframeTab($meal, $this->proposal)
        ->call('openProgressModal', $indicator->id)
        ->set('progressValue', '12')
        ->call('saveProgress')
        ->assertHasNoErrors();

    expect($indicator->progress()->sole()->recorded_by)->toBe($meal->id)
        ->and($indicator->fresh()->latestValue())->toBe(12.0);
});

test('the logframe measurement action enforces permission and proposal scope', function () {
    $local = Indicator::factory()->for(logframeNode($this->proposal, ResultType::Output))->create();
    $foreign = Indicator::factory()->for(logframeNode(logframeProposal($this->program), ResultType::Output))->create();

    logframeTab(User::factory()->role('Financial')->create(), $this->proposal)
        ->call('openProgressModal', $local->id)
        ->assertForbidden();

    logframeTab(mealManager(), $this->proposal)
        ->call('openProgressModal', $foreign->id)
        ->assertNotFound();
});

test('a report share blocks manual measurement only in its own month', function () {
    $this->travelTo('2026-11-26');
    $indicator = Indicator::factory()->for(logframeNode($this->proposal, ResultType::Output))->create();
    $target = PlanIndicator::factory()->forProposal()->for($indicator)->create();
    $report = MonthlyReport::factory()->create(['period' => '2026-11-01']);
    $line = MonthlyReportLine::factory()->for($report)->create();
    MonthlyReportLineShare::factory()->for($line, 'line')->for($target)->create();

    logframeTab(mealManager(), $this->proposal)
        ->call('openProgressModal', $indicator->id)
        ->set('progressValue', '12')
        ->call('saveProgress')
        ->assertHasErrors(['progressDate']);

    expect($indicator->progress()->exists())->toBeFalse();

    logframeTab(mealManager(), $this->proposal)
        ->call('openProgressModal', $indicator->id)
        ->set('progressDate', '2026-10-31')
        ->set('progressValue', '10')
        ->call('saveProgress')
        ->assertHasNoErrors();
});

test('the proposal page shows the logical framework inside the proposal card', function () {
    $user = User::factory()->role('Financial')->create();

    Livewire::actingAs($user)
        ->test('pages::proposals.show', ['proposal' => $this->proposal])
        ->assertSeeLivewire('proposals.logframe');
});

test('MEAL builds the four levels and links the root to the program framework', function () {
    $meal = mealManager();
    $programImpact = Result::factory()->type(ResultType::Impact)->create(['program_id' => $this->program->id]);

    $tab = logframeTab($meal, $this->proposal)
        ->call('openCreateModal')
        ->set('statement', 'Families in the district are food secure.')
        ->set('resultType', 'impact')
        ->set('contributesToId', (string) $programImpact->id)
        ->call('saveResult')
        ->assertHasNoErrors();

    $impact = $this->proposal->results()->where('type', 'impact')->sole();

    $tab->call('openCreateModal', $impact->id)
        ->assertSet('resultType', 'outcome')
        ->set('statement', 'Households grow more of their own food.')
        ->call('saveResult')
        ->assertHasNoErrors();

    $outcome = $this->proposal->results()->where('type', 'outcome')->sole();

    $tab->call('openCreateModal', $outcome->id)
        ->assertSet('resultType', 'output')
        ->set('statement', 'Farmers trained in drip irrigation.')
        ->call('saveResult')
        ->assertHasNoErrors();

    $output = $this->proposal->results()->where('type', 'output')->sole();

    $tab->call('openCreateModal', $output->id)
        ->assertSet('resultType', 'activity')
        ->set('statement', 'Run four training sessions.')
        ->call('saveResult')
        ->assertHasNoErrors()
        // Results start folded (proposal page redesign): open them to see the activity.
        ->call('openAll')
        ->assertSee('Run four training sessions.');

    $activity = $this->proposal->results()->where('type', 'activity')->sole();

    expect($impact->contributes_to_result_id)->toBe($programImpact->id)
        ->and($impact->program_id)->toBe($this->program->id)
        ->and($activity->parent_id)->toBe($output->id)
        ->and($activity->program_id)->toBe($this->program->id);

    $tab->assertSeeHtml('data-test="add-child-result-'.$output->id.'"')
        ->assertDontSeeHtml('data-test="add-child-result-'.$activity->id.'"');
});

test('the contributes-to picker offers only program-framework results of the proposal programs', function () {
    $meal = mealManager();
    $ownProgramResult = Result::factory()->type(ResultType::Outcome)->create(['program_id' => $this->program->id]);
    $otherProgramResult = Result::factory()->type(ResultType::Outcome)->create(['program_id' => Program::factory()->create()->id]);
    $otherProposalRoot = logframeNode(logframeProposal($this->program), ResultType::Impact, programId: $this->program->id);

    $options = logframeTab($meal, $this->proposal)
        ->call('openCreateModal')
        ->set('resultType', 'impact')
        ->instance()
        ->contributesToOptions
        ->modelKeys();

    expect($options)->toBe([$ownProgramResult->id])
        ->not->toContain($otherProgramResult->id)
        ->not->toContain($otherProposalRoot->id);
});

test('Managers and MEAL officers read the framework but cannot write it', function (string $role) {
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $tab = fn () => logframeTab(userWithRole($role), $this->proposal);

    $tab()
        ->assertSee($impact->statement)
        ->assertDontSeeHtml('data-test="add-child-result-'.$impact->id.'"')
        ->assertDontSeeHtml('data-test="delete-result-');

    $tab()->call('openCreateModal', $impact->id)->assertForbidden();
    $tab()->call('openEditModal', $impact->id)->assertForbidden();
    $tab()->call('confirmDelete', $impact->id)->assertForbidden();
})->with(['Managers', 'MEAL']);

test('a proposal editor without results permissions cannot write the framework', function () {
    $financial = User::factory()->role('Financial')->create();
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $tab = fn () => logframeTab($financial, $this->proposal);

    $tab()->call('openCreateModal')->assertForbidden();
    $tab()->call('openEditModal', $impact->id)->assertForbidden();
    $tab()->call('saveResult')->assertForbidden();
    $tab()->call('confirmDelete', $impact->id)->assertForbidden();
    $tab()->call('deleteResult')->assertForbidden();

    $tab()->assertSee($impact->statement)
        ->assertDontSeeHtml('data-test="add-child-result-')
        ->assertDontSeeHtml('data-test="edit-result-')
        ->assertDontSeeHtml('data-test="create-logframe-result"');

    expect(Result::query()->count())->toBe(1);
});

test('another proposal\'s result cannot be reached from this tab', function () {
    $meal = mealManager();
    $foreignOutcome = logframeNode(logframeProposal($this->program), ResultType::Outcome, programId: $this->program->id);
    $tab = fn () => logframeTab($meal, $this->proposal);

    $tab()->call('openCreateModal', $foreignOutcome->id)->assertNotFound();
    $tab()->call('openEditModal', $foreignOutcome->id)->assertNotFound();
    $tab()->call('confirmDelete', $foreignOutcome->id)->assertNotFound();

    $tab()->call('openCreateModal')
        ->set('statement', 'Farmers trained in drip irrigation.')
        ->set('resultType', 'output')
        ->set('parentId', (string) $foreignOutcome->id)
        ->call('saveResult')
        ->assertHasErrors(['parentId' => __('results_framework.other_framework')]);

    expect($this->proposal->results()->count())->toBe(0);
});

test('the framework is editable at the concept note stage', function () {
    $meal = mealManager();

    expect($this->proposal->refresh()->status->value)->toBe('concept note');

    logframeTab($meal, $this->proposal)
        ->assertSeeHtml('data-test="create-logframe-result"')
        ->assertDontSee(__('results_framework.locked_read_only'))
        ->call('openCreateModal')
        ->set('statement', 'Families are food secure.')
        ->set('resultType', 'impact')
        ->call('saveResult')
        ->assertHasNoErrors();

    expect($this->proposal->results()->count())->toBe(1);
});

test('after submission only results.update holders change the structure', function () {
    DB::table('proposals')->where('id', $this->proposal->id)->update(['status' => 'submitted']);
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $creator = User::factory()->create(['employee_id' => holdMealManagerSlot()]);
    $creator->givePermissionTo('results.create');

    logframeTab($creator, $this->proposal)
        ->assertSee(__('results_framework.locked_read_only'))
        ->assertDontSeeHtml('data-test="create-logframe-result"')
        ->assertDontSeeHtml('data-test="add-child-result-'.$impact->id.'"')
        ->call('openCreateModal')
        ->set('statement', 'Households grow more of their own food.')
        ->set('resultType', 'outcome')
        ->set('parentId', (string) $impact->id)
        ->call('saveResult')
        ->assertHasErrors(['statement' => __('results_framework.structural_lock')]);

    logframeTab(userWithRole('General Manager'), $this->proposal)
        ->assertDontSee(__('results_framework.locked_read_only'))
        ->call('openCreateModal', $impact->id)
        ->set('statement', 'Households grow more of their own food.')
        ->call('saveResult')
        ->assertHasNoErrors();

    expect($this->proposal->results()->count())->toBe(2);
});

test('cross-cutting results render as their own roots after the chain', function () {
    $viewer = User::factory()->role('Team Member')->create();
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $crossCutting = logframeNode($this->proposal, ResultType::CrossCutting, programId: $this->program->id);

    logframeTab($viewer, $this->proposal)
        ->assertSeeHtml('data-result-type="cross-cutting"')
        ->assertSeeInOrder([$impact->statement, $crossCutting->statement]);
});

test('a proposal spanning programs shows the multi-program badge', function () {
    $viewer = User::factory()->role('Team Member')->create();

    logframeTab($viewer, $this->proposal)->assertDontSee(__('results_framework.multi_program'));
    logframeTab($viewer, logframeProposal($this->program, Program::factory()->create()))
        ->assertSee(__('results_framework.multi_program'));
});

test('the tab holds a flat query count whatever the framework size', function () {
    $user = mealManager();
    $programImpact = Result::factory()->type(ResultType::Impact)->create(['program_id' => $this->program->id]);

    $seed = function (int $outputs) use ($programImpact): void {
        $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
        $impact->forceFill(['contributes_to_result_id' => $programImpact->id])->save();
        $outcome = logframeNode($this->proposal, ResultType::Outcome, $impact);

        foreach (range(1, $outputs) as $index) {
            $output = logframeNode($this->proposal, ResultType::Output, $outcome);
            logframeNode($this->proposal, ResultType::Activity, $output);
            insertIndicator($output->id);
        }

        Result::factory()->type(ResultType::Outcome)->create(['program_id' => $this->program->id]);
    };

    $countQueries = function () use ($user): array {
        // The first render warms the permission cache; count the second.
        logframeTab($user, $this->proposal);
        DB::flushQueryLog();
        DB::enableQueryLog();

        logframeTab($user, $this->proposal);

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $queries;
    };

    $seed(1);
    $small = $countQueries();

    $seed(14);
    $large = $countQueries();

    expect(count($large))->toBe(count($small))
        ->and(collect($large)->filter(fn (string $sql): bool => str_contains($sql, 'amount'))->all())->toBe([]);
});

test('a project proposal gets one logframe task for the MEAL Manager', function () {
    $employeeId = holdMealManagerSlot();
    $actor = User::factory()->role('Financial')->create();
    $this->actingAs($actor);

    $task = app(SyncLogframeTask::class)->ensure($this->proposal);
    app(SyncLogframeTask::class)->ensure($this->proposal);

    expect($task->kind)->toBe(TaskKind::Logframe)
        ->and($task->taskAssignees()->pluck('employee_id')->all())->toBe([$employeeId])
        ->and(Task::query()->withoutGlobalScopes()->where('kind', 'logframe')->count())->toBe(1);
});

test('confirming the framework needs a result, then closes the task', function () {
    $meal = mealManager();
    $this->actingAs($meal);
    $task = app(SyncLogframeTask::class)->ensure($this->proposal);

    logframeTab($meal, $this->proposal)
        ->call('markDone')
        ->assertHasErrors('doneNote')
        ->assertDontSeeHtml('data-test="framework-task-done"');

    logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);

    // Checks are still open, so the redesign asks for a reason.
    logframeTab($meal, $this->proposal)
        ->set('doneNote', 'Targets follow the donor call next week')
        ->call('markDone')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="framework-task-done"');

    expect($task->fresh()->status)->toBe(TaskStatus::Done);
});

test('marking the framework as done tells the program manager (user decision 2026-11-19)', function () {
    $meal = mealManager();
    $managerEmployeeId = insertHrEmployee(firstNameEn: 'Pia', lastNameEn: 'Manager');
    $manager = userWithRole('Managers', $managerEmployeeId);
    $this->program->forceFill(['manager_id' => $managerEmployeeId])->save();
    $creator = User::factory()->role('Financial')->create();
    ProposalStatusNote::query()->create([
        'proposal_id' => $this->proposal->id,
        'status' => ProposalStatus::ConceptNote,
        'context' => 'Recorded',
        'date' => today()->toDateString(),
        'changed_by' => $creator->id,
        'is_correction' => false,
    ]);
    logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);

    logframeTab($meal, $this->proposal)->set('doneNote', 'Targets follow later')->call('markDone');

    $confirmed = fn (User $user): int => $user->fresh()->notifications->filter(fn ($note): bool => str_contains(json_encode($note->data), 'logframe_confirmed'))->count();

    expect($confirmed($manager))->toBe(1)
        ->and($confirmed($creator))->toBe(0)
        ->and($confirmed($meal))->toBe(0);
});

test('the logframe opens on the first outcome with its outputs collapsed', function () {
    $meal = mealManager();
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $outcome = logframeNode($this->proposal, ResultType::Outcome, $impact);
    $output = logframeNode($this->proposal, ResultType::Output, $outcome);

    logframeTab($meal, $this->proposal)
        ->assertSeeHtml('data-test="outcome-panel-'.$outcome->id.'"')
        ->assertSeeHtml('data-test="node-toggle-'.$output->id.'"')
        ->assertSeeHtmlInOrder(['data-test="node-body-'.$output->id.'"', 'data-open="false"'])
        ->assertDontSeeHtml('data-test="node-toggle-'.$impact->id.'"');
});

test('the activity calendar starts closed behind a toggle', function () {
    $meal = mealManager();
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $output = logframeNode($this->proposal, ResultType::Output, logframeNode($this->proposal, ResultType::Outcome, $impact));
    logframeNode($this->proposal, ResultType::Activity, $output);

    Livewire::actingAs($meal)
        ->test('proposals.activity-calendar', ['proposalId' => $this->proposal->id])
        ->assertSeeHtml("calendarOpen: window.location.hash === '#activity-calendar'")
        ->assertSeeHtml('data-test="calendar-toggle"');
});

test('the framework box shows the activity calendar under the framework', function () {
    $meal = mealManager();
    $impact = logframeNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $output = logframeNode($this->proposal, ResultType::Output, logframeNode($this->proposal, ResultType::Outcome, $impact));
    logframeNode($this->proposal, ResultType::Activity, $output);

    logframeTab($meal, $this->proposal)
        ->assertSeeHtmlInOrder(['data-test="framework-body"', 'id="activity-calendar"', 'data-test="activity-calendar"']);
});
