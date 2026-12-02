<?php

use App\Enums\AssignmentStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Assignment;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Support\Reporting\ReportPlace;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The project page no longer carries a "Report template" tab (Task 1.9): the
| template lives on its own page, report-templates.show. An old
| `projects.show?tab=template` link follows the location row to the template
| at its place for its proposal, never through project_id.
*/

beforeEach(fn () => $this->travelTo('2026-10-14 10:00:00'));

/**
 * A project row with a proposal of its own, and a template at the row's place
 * carried by that proposal.
 *
 * @return array{project: Project, row: ProposalLocation, proposal: Proposal, template: ReportTemplate}
 */
function rtpPlaced(): array
{
    $project = Project::factory()->approved()->create(['status' => ProjectStatus::Approved, 'start_date' => '2026-11-01', 'end_date' => '2027-10-31']);

    return Activity::withoutRecording(function () use ($project): array {
        $proposal = Proposal::factory()->create([
            'name' => 'Place proposal',
            'status' => ProposalStatus::Approved,
            'actual_date_begin' => '2026-11-01',
            'actual_date_end' => '2027-10-31',
        ]);
        $row = ProposalLocation::factory()->forProject($project)->create([
            'proposal_id' => $proposal->id,
            'status' => $project->status,
            'start_date' => $project->start_date,
            'end_date' => $project->end_date,
        ]);

        if ($project->center_id !== null) {
            $row->centers()->create(['center_id' => $project->center_id]);
        }

        Assignment::query()->create([
            'assignable_type' => 'proposal_location',
            'assignable_id' => $row->id,
            'field' => 'responsible_employee_id',
            'employee_id' => (int) $project->user_id,
            'status' => AssignmentStatus::Acknowledged->value,
            'responded_at' => now(),
        ]);

        $place = new ReportPlace((int) $project->city_id, (int) $project->program_id, $row->centers()->value('center_id'), false);
        $template = ReportTemplate::factory()->forPlace($place, $proposal)->create();

        return ['project' => $project, 'row' => $row, 'proposal' => $proposal, 'template' => $template];
    });
}

/**
 * @param  array<string, string>  $query
 */
function rtpPage(array $query, ProposalLocation $row): Testable
{
    return Livewire::actingAs(mealManager())->withQueryParams($query)->test('pages::projects.show', ['project' => $row->slug]);
}

test('the old template tab link redirects to the template page of the location place', function () {
    ['row' => $row, 'template' => $template] = rtpPlaced();

    rtpPage(['tab' => 'template'], $row)->assertRedirect(route('report-templates.show', $template));
});

test('a template id of the link is honoured only when it belongs to that location', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $first] = rtpPlaced();
    $second = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->forPlace($first->place(), $proposal)->create());
    $foreign = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create());

    rtpPage(['tab' => 'template', 'template' => (string) $second->id], $row)->assertRedirect(route('report-templates.show', $second));
    rtpPage(['tab' => 'template', 'template' => (string) $foreign->id], $row)->assertRedirect(route('report-templates.show', $first));
});

test('a location without a template keeps the default tab and shows no template tab', function () {
    ['row' => $row, 'template' => $template] = rtpPlaced();
    $template->delete();

    rtpPage(['tab' => 'template'], $row)
        ->assertNoRedirect()
        ->assertSet('tab', 'template')
        ->assertDontSeeHtml('data-report-template');
});

test('a project page without the tab query never redirects', function () {
    ['row' => $row] = rtpPlaced();

    rtpPage([], $row)->assertNoRedirect();
});
