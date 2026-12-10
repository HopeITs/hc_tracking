<?php

use App\Enums\AssignmentStatus;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Assignment;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The project page no longer carries a "Report template" tab (Task 1.9): the
| template lives on its own page, report-templates.show. An old
| `projects.show?tab=template` link follows the location row to the template
| at its place for its proposal, never through a project.
*/

beforeEach(fn () => $this->travelTo('2026-10-14 10:00:00'));

/**
 * A place with a proposal of its own, and a template at the row's place
 * carried by that proposal.
 *
 * @return array{row: ProposalLocation, proposal: Proposal, template: ReportTemplate}
 */
function rtpPlaced(): array
{
    return Activity::withoutRecording(function (): array {
        $proposal = Proposal::factory()->create([
            'name' => 'Place proposal',
            'status' => ProposalStatus::Approved,
            'actual_date_begin' => '2026-11-01',
            'actual_date_end' => '2027-10-31',
        ]);
        $row = placeRowFrom(['status' => 'approved', 'start_date' => '2026-11-01', 'end_date' => '2027-10-31'], proposal: $proposal);

        Assignment::query()->create([
            'assignable_type' => 'proposal_location',
            'assignable_id' => $row->id,
            'field' => 'responsible_employee_id',
            'employee_id' => (int) $row->responsible_employee_id,
            'status' => AssignmentStatus::Acknowledged->value,
            'responded_at' => now(),
        ]);

        $template = ReportTemplate::factory()->forPlace($row->place(), $proposal)->create();

        return ['row' => $row, 'proposal' => $proposal, 'template' => $template];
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
})->skip('Removed with the project page (spec 2026-12-09): the project page and its ?tab=template link are gone; old links land on the proposal (legacy.center).');

test('a template id of the link is honoured only when it belongs to that location', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $first] = rtpPlaced();
    $second = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->forPlace($first->place(), $proposal)->create());
    $foreign = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create());

    rtpPage(['tab' => 'template', 'template' => (string) $second->id], $row)->assertRedirect(route('report-templates.show', $second));
    rtpPage(['tab' => 'template', 'template' => (string) $foreign->id], $row)->assertRedirect(route('report-templates.show', $first));
})->skip('Removed with the project page (spec 2026-12-09): the project page and its ?tab=template link are gone; old links land on the proposal (legacy.center).');

test('a location without a template keeps the default tab and shows no template tab', function () {
    ['row' => $row, 'template' => $template] = rtpPlaced();
    $template->delete();

    rtpPage(['tab' => 'template'], $row)
        ->assertNoRedirect()
        ->assertSet('tab', 'template')
        ->assertDontSeeHtml('data-report-template');
})->skip('Removed with the project page (spec 2026-12-09): the project page and its ?tab=template link are gone; old links land on the proposal (legacy.center).');

test('a project page without the tab query never redirects', function () {
    ['row' => $row] = rtpPlaced();

    rtpPage([], $row)->assertNoRedirect();
})->skip('Removed with the project page (spec 2026-12-09): the project page and its ?tab=template link are gone; old links land on the proposal (legacy.center).');
