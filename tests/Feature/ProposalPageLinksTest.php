<?php

use App\Enums\ProposalStatus;
use App\Enums\ReviewStage;
use App\Models\Activity;
use App\Models\Proposal;
use App\Models\ProposalReviewer;

/*
| How links land on a proposal's own page. Carried over from the project
| Story's tests (2026-12-09: the project page is gone, these rules are the
| proposal page's own).
*/

beforeEach(function () {
    $this->travelTo('2026-09-15 09:00:00');
});

/**
 * A proposal at the given status, with one place on it.
 */
function proposalWithOnePlace(ProposalStatus $status): Proposal
{
    return placeRowFrom(
        ['user_id' => insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Darwish')],
        proposal: Proposal::factory()->create(['status' => $status]),
    )->proposal;
}

// Stage 3: the tabs became folded sections. A bare link shows them all folded;
// a tab link opens its section.
test('every proposal link opens the proposal page, with the tab and agreement deep link kept', function (array $query, ?string $panel) {
    $proposal = proposalWithOnePlace(ProposalStatus::Submitted);

    $page = $this->actingAs(userWithRole('General Manager'))
        ->get(route('proposals.show', ['proposal' => $proposal, ...$query]))
        ->assertOk()
        ->assertSeeHtml('data-test="proposal-card"')
        ->assertSeeHtml('data-test="more-sections"');

    $panel === null
        ? $page->assertDontSeeHtml('data-tab-panel=')
        : $page->assertSeeHtml('data-tab-panel="'.$panel.'"');
})->with([
    'bare' => [[], null],
    'a tab' => [['tab' => 'plan'], 'plan'],
    'the record-agreement link' => [['record_agreement' => '1'], null],
    'the set-grant-dates link' => [['grant_dates' => '1'], null],
]);

test('a reviewer opening a proposal lands on its own page, on the tab they ask for', function () {
    $proposal = proposalWithOnePlace(ProposalStatus::ConceptNoteReview);
    $employeeId = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Reviewer');
    ProposalReviewer::factory()->create(['proposal_id' => $proposal->id, 'stage' => ReviewStage::ConceptNote, 'employee_id' => $employeeId]);
    $reviewer = userWithRole('Team Member', $employeeId);

    // Folded sections (stage 3): a bare visit flags the reviewer's turn on the
    // "History & approvals" row; the review link (?ptab=status) opens it.
    $this->actingAs($reviewer)
        ->get(route('proposals.show', $proposal))
        ->assertOk()
        ->assertSee(__('proposals.sections.flag_your_review'));

    $this->actingAs($reviewer)
        ->get(route('proposals.show', ['proposal' => $proposal, 'ptab' => 'status']))
        ->assertOk()
        ->assertSeeHtml('data-tab-panel="status"');

    $this->actingAs($reviewer)
        ->get(route('proposals.show', ['proposal' => $proposal, 'tab' => 'plan']))
        ->assertOk()
        ->assertSeeHtml('data-tab-panel="plan"');
});

test('a proposal with no place still opens its own page on the desk', function () {
    $loose = Activity::withoutRecording(fn () => Proposal::factory()->create());

    $this->actingAs(userWithRole('General Manager'))
        ->get(route('proposals.show', ['proposal' => $loose, 'tab' => 'plan']))
        ->assertOk()
        ->assertSeeHtml('data-detail-back')
        ->assertSeeHtml('data-tab-panel="plan"');
});
