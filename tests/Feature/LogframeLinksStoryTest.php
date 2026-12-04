<?php

use App\Enums\ResultType;
use App\Enums\ReviewStage;
use App\Models\Program;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\ProposalReviewer;
use App\Models\Result;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->user = User::factory()->role('MEAL')->create();
    $this->program = Program::factory()->create();
    $this->proposal = Proposal::factory()->create();
    $this->project = Project::factory()->create(['program_id' => $this->program->id]);
    DB::table('project_proposal')->insert(['project_id' => $this->project->id, 'proposal_id' => $this->proposal->id, 'target_beneficiaries' => 10]);
});

test('the empty targets checklist switches the proposal to the logframe tab in place', function () {
    Livewire::actingAs($this->user)->test('pages::proposals.show', ['proposal' => $this->proposal, 'embedded' => true])
        ->set('tab', 'targets')
        ->assertSeeHtml('data-test="open-logframe-tab"')
        ->assertDontSeeHtml('tab=logframe')
        ->set('tab', 'logframe')
        ->assertSet('tab', 'logframe');
});

test('the results framework never sends a proposal card to the project page, and leaves out a proposal the user cannot open', function () {
    Result::factory()->create(['type' => ResultType::Impact, 'program_id' => $this->program->id, 'proposal_id' => $this->proposal->id]);

    Livewire::actingAs($this->user)->test('pages::results.index')
        ->assertDontSeeHtml('data-test="proposal-logframe-card-'.$this->proposal->id.'"')
        ->assertDontSeeHtml('#proposal"')
        ->assertDontSeeHtml('data-test="proposal-logframes"');
});

test('the results framework links a proposal card to the proposal page for its reviewer', function () {
    $employeeId = insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Reviewer');
    $reviewer = userWithRole('MEAL', $employeeId);
    ProposalReviewer::factory()->create(['proposal_id' => $this->proposal->id, 'stage' => ReviewStage::ConceptNote, 'employee_id' => $employeeId]);
    Result::factory()->create(['type' => ResultType::Impact, 'program_id' => $this->program->id, 'proposal_id' => $this->proposal->id]);

    Livewire::actingAs($reviewer)->test('pages::results.index')
        ->assertSeeHtml('href="'.e(route('proposals.show', ['proposal' => $this->proposal, 'ptab' => 'logframe'])).'"')
        ->assertDontSeeHtml('#proposal"');
});
