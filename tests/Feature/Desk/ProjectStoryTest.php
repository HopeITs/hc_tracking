<?php

use App\Enums\ProposalStatus;
use App\Enums\ReviewStage;
use App\Models\Activity;
use App\Models\DonorProposal;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalReviewer;
use App\Models\UserNotification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-09-15 09:00:00');
});

/**
 * A place of one proposal at the given status, owned by the given HR employee.
 */
function storyProject(ProposalStatus $status, ?int $ownerEmployeeId = null, string $projectStatus = 'draft'): ProposalLocation
{
    return placeRowFrom(
        ['user_id' => $ownerEmployeeId ?? insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Darwish')],
        $projectStatus,
        Proposal::factory()->create(['status' => $status]),
    );
}

test('the Story marks the chapters before the lead proposal done, its own chapter now and the rest later', function () {
    $project = storyProject(ProposalStatus::ProposalDraft);

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSeeHtml('data-chapter="0" data-state="done"')
        ->assertSeeHtml('data-chapter="1" data-state="done"')
        ->assertSeeHtml('data-chapter="2" data-state="now"')
        ->assertSeeHtml('data-chapter="3" data-state="later"')
        ->assertSeeHtml('data-chapter="6" data-state="later"')
        ->assertSee('Finish the proposal and send it for review');
})->skip('Removed with the project page (spec 2026-12-09): the Story and its chapters are gone');

test('a running project with last month\'s report still open is off track and asks its owner to submit it', function () {
    $owner = userWithRole('Managers', insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Darwish'));
    $project = storyProject(ProposalStatus::Active, $owner->employee_id, 'active');
    // The report must sit at the row's place for the Story to read it (Y-16).
    Activity::withoutRecording(fn () => reportAtRow($project, ['period' => '2026-08-01']));

    Livewire::actingAs($owner)
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSeeHtml('data-chapter="5" data-state="now"')
        ->assertSee('Submit the August 2026 report')
        ->assertSee('Off track')
        ->assertSee('This one is yours.')
        ->assertDontSeeHtml('data-test="story-nudge"');
})->skip('Removed with the project page (spec 2026-12-09): the Story and its next-step card are gone');

test('the monthly reports card of a running project opens the Report Tracker', function () {
    $owner = userWithRole('Managers', insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Darwish'));
    $project = storyProject(ProposalStatus::Active, $owner->employee_id, 'active');

    Livewire::actingAs($owner)
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSeeHtmlInOrder(['data-test="story-reporting"', 'href="'.route('active-reports.index', ['kind' => 'monthly']).'"', __('story.open.monthly_reports').'</a>']);
})->skip('Removed with the project page (spec 2026-12-09): the Story and its monthly reports card are gone');

test('nudging the holder of the next step reaches them once a day', function () {
    $owner = userWithRole('Managers', insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Darwish'));
    $viewer = userWithRole('General Manager', insertHrEmployee(firstNameEn: 'Sami'));
    $project = storyProject(ProposalStatus::ConceptNote, $owner->employee_id);

    $story = Livewire::actingAs($viewer)
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSee('Waiting on Rana Darwish.')
        ->assertSeeHtml('data-test="story-nudge"')
        ->call('nudgeNextStep')
        ->call('nudgeNextStep');

    // Y-17: the Story's subject is the location row.
    expect(UserNotification::query()->forUser($owner)->count())->toBe(1)
        ->and(Activity::query()->where('event', 'nudge.logged')->where('subject_id', $project->id)->count())->toBe(1);
})->skip('Removed with the project page (spec 2026-12-09): the Story and its nudge are gone');

test('the Story shows money received only to viewers who may see money', function () {
    $project = storyProject(ProposalStatus::Active, projectStatus: 'active');
    $proposal = $project->proposal;
    Activity::withoutRecording(fn () => DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => 1000]));

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSeeHtml('data-test="story-received"');

    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertDontSeeHtml('data-test="story-received"');
})->skip('Removed with the project page (spec 2026-12-09): the Story is gone; money on the proposal page is covered below');

// User decision 2026-11-19: a proposal link opens the proposal's own page,
// no longer its project Story (the redirect was removed).
// Stage 3: the tabs became folded sections. A bare link shows them all folded;
// a tab link opens its section.
test('every proposal link opens the proposal page, with the tab and agreement deep link kept', function (array $query, ?string $panel) {
    $project = storyProject(ProposalStatus::Submitted);
    $proposal = $project->proposal;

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
    $project = storyProject(ProposalStatus::ConceptNoteReview);
    $proposal = $project->proposal;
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

test('a proposal on no project still opens its own page on the desk', function () {
    $loose = Activity::withoutRecording(fn () => Proposal::factory()->create());

    $this->actingAs(userWithRole('General Manager'))
        ->get(route('proposals.show', ['proposal' => $loose, 'tab' => 'plan']))
        ->assertOk()
        ->assertSeeHtml('data-detail-back')
        ->assertSeeHtml('data-tab-panel="plan"');
});

test('the Story embeds the chosen proposal on the asked tab and ignores a proposal from another project', function () {
    $project = storyProject(ProposalStatus::Submitted);
    // Y-16, D-93: the page's lead is the proposal behind its row, not
    // whichever the pivot happens to return first.
    $lead = $project->proposal;
    $second = Activity::withoutRecording(fn () => Proposal::factory()->create(['status' => ProposalStatus::ConceptNote]));
    $stranger = Activity::withoutRecording(fn () => Proposal::factory()->create());
    $viewer = userWithRole('General Manager');

    // Y-16, D-93: the page's proposals are its row's — exactly one. A pivot
    // extra like $second is as foreign to it as $stranger, so the embeddable
    // one is the row's own.
    Livewire::actingAs($viewer)->withQueryParams(['proposal' => (string) $lead->id, 'ptab' => 'deadlines'])
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSet('embeddedProposalId', $lead->id)
        ->assertSeeHtml('data-proposal-id="'.$lead->id.'"')
        ->assertSeeHtml('data-tab-panel="deadlines"')
        ->assertDontSeeHtml('data-compact-proposal');

    Livewire::actingAs($viewer)->withQueryParams(['ptab' => 'deadlines'])
        ->test('pages::proposals.show', ['proposal' => $second, 'embedded' => true])
        ->assertSet('tab', 'deadlines')
        ->assertSeeHtml('data-tab-panel="deadlines"')
        ->assertSeeHtml('data-embedded-proposal-head')
        ->assertDontSeeHtml('data-detail-back');

    // A stranger's proposal is ignored and the page falls back to its own
    // lead. Which one that is comes from ProjectStage, which slice 4 moves to
    // the row, so this asserts it is one of the project's own rather than a
    // fixed id the pivot order would decide.
    $own = [$project->refresh()->proposal_id];

    $page = Livewire::actingAs($viewer)->withQueryParams(['proposal' => (string) $stranger->id])
        ->test('pages::projects.show', ['project' => $project->slug]);

    expect($own)->toContain($page->instance()->embeddedProposalId)
        ->and($own)->not->toContain($stranger->id);
})->skip('Removed with the project page (spec 2026-12-09): the Story and the embedded mode of proposals.show are gone');

test('the compact embedded proposal hides the tabs until one is picked', function () {
    $proposal = storyProject(ProposalStatus::Submitted)->proposal;

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::proposals.show', ['proposal' => $proposal, 'embedded' => true, 'compact' => true])
        ->assertSeeHtml('data-compact-proposal')
        // The way to the full proposal is in the head, above the readings, not under them.
        ->assertSeeHtmlInOrder(['data-embedded-proposal-head', 'data-open-proposal-page', 'data-compact-proposal'])
        ->assertDontSeeHtml('data-tab-panel')
        ->set('tab', 'deadlines')
        ->assertSet('compact', false)
        ->assertSeeHtml('data-tab-panel="deadlines"')
        ->assertSeeHtml('data-hide-details')
        ->set('compact', true)
        ->assertDontSeeHtml('data-tab-panel');
})->skip('Removed with the project page (spec 2026-12-09): the embedded (compact) mode of proposals.show went with its only host');

test('the embedded proposal funding tab shows the table without the overview toggle', function () {
    $proposal = storyProject(ProposalStatus::Approved)->proposal;

    Livewire::actingAs(userWithRole('General Manager'))->withQueryParams(['ptab' => 'funding'])
        ->test('pages::proposals.show', ['proposal' => $proposal, 'embedded' => true])
        ->assertDontSee(__('finance_tables.view_overview'));
})->skip('Removed with the project page (spec 2026-12-09): the embedded mode of proposals.show went with its only host');

test('the proposal page keeps money from a viewer without money permission', function () {
    // 2026-12-09: the embedded mode went with the project page; a delivery
    // role now opens the funded proposal itself (proposals.view-funded), and
    // the money still stays behind its own permissions.
    $project = storyProject(ProposalStatus::Active, projectStatus: 'active');
    $proposal = $project->proposal;
    Activity::withoutRecording(fn () => DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => 987654]));

    Livewire::actingAs(userWithRole('General Manager'))->withQueryParams(['ptab' => 'funding'])
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertSee('987,654');

    Livewire::actingAs(userWithRole('Team Member'))->withQueryParams(['ptab' => 'funding'])
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertOk()
        ->assertDontSee('987,654');
});

test('a rejected proposal keeps its owner on the next step but offers no nudge', function () {
    $owner = userWithRole('Managers', insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Darwish'));
    $project = storyProject(ProposalStatus::Rejected, $owner->employee_id);

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSee('Waiting on Rana Darwish.')
        ->assertDontSeeHtml('data-test="story-nudge"');
})->skip('Removed with the project page (spec 2026-12-09): the Story and its next-step card are gone');
