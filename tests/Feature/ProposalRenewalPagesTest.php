<?php

use App\Enums\Currency;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-14 10:00:00');
    $this->user = User::factory()->role('General Manager')->create();
    $cityId = insertHrCity();
    $programId = Program::factory()->create()->id;
    $this->previous = Activity::withoutRecording(function () use ($cityId, $programId): Proposal {
        $proposal = Proposal::factory()->running()->create([
            'name' => 'Winter Shelter 2026',
            'internal_project_number' => 'HC-2026-410',
            'planned_date_begin' => '2026-01-01',
            'planned_date_end' => '2026-12-31',
            'requested_budget' => '987654.00',
            'requested_currency' => Currency::Usd,
            'donor_id' => Donor::factory()->create(['name' => 'Hope Donor']),
        ]);
        // Y-16 (D-93): the page is a place of this proposal, so the funding
        // history it reads is this proposal's and its renewals. The row has a
        // city and a centre in it, which the renewal form then validates against.
        $this->row = ProposalLocation::factory()->create(['proposal_id' => $proposal->id, 'program_id' => $programId, 'city_id' => $cityId, 'city_wide' => false, 'template_confirmed_at' => '2026-01-01 00:00:00', 'target_beneficiaries' => 300]);
        $this->row->centers()->create(['center_id' => insertHrCenter($cityId)]);

        return $proposal;
    });
});

test('the create form offers the renewable proposals and previews what is copied', function () {
    Proposal::factory()->create(['internal_project_number' => 'HC-2026-411']);

    $form = Livewire::actingAs($this->user)->test('pages::proposals.index')->call('openCreateModal');

    expect(collect($form->get('renewableProposals'))->pluck('id')->all())->toBe([$this->previous->id]);

    $form->set('previousProposalId', (string) $this->previous->id)
        ->assertSet('name', 'Winter Shelter 2026')
        ->assertSet('plannedDateBegin', '2027-01-01')
        ->assertSet('plannedDateEnd', '2027-12-31')
        ->assertSet('internalProjectNumber', '')
        ->assertSee('Will be copied')
        ->assertSee('Will not be copied')
        ->assertDontSee('987654');
});

test('saving a renewal goes through the clone and lands a linked concept note', function () {
    $form = Livewire::actingAs($this->user)->test('pages::proposals.index')
        ->call('openCreateModal')
        ->set('previousProposalId', (string) $this->previous->id)
        ->set('internalProjectNumber', 'HC-2027-100')
        ->call('saveProposal')
        ->assertHasNoErrors();

    $renewal = Proposal::query()->where('internal_project_number', 'HC-2027-001')->sole();

    expect($renewal->previous_proposal_id)->toBe($this->previous->id)
        ->and($renewal->status)->toBe(ProposalStatus::ConceptNote)
        // Y-17: the clone copies the previous proposal's **places** (D-30, D-84).
        ->and($renewal->locations()->pluck('city_id')->all())->toBe([$this->row->city_id])
        ->and($renewal->donor_id)->toBe($this->previous->donor_id);

    $form->assertSet('showProposalModal', false);
});

test('a proposal that cannot be renewed is refused', function () {
    $concept = Proposal::factory()->create();

    Livewire::actingAs($this->user)->test('pages::proposals.index')
        ->call('openCreateModal')
        ->set('previousProposalId', (string) $concept->id)
        ->assertSet('previousProposalId', '')
        ->set('internalProjectNumber', 'HC-2027-101')
        ->assertHasNoErrors();

    expect(DB::table('proposals')->whereNotNull('previous_proposal_id')->count())->toBe(0);
});

// The renewal chain now shows only inside the project page (embedded proposal).
test('the embedded proposal shows the renewal chain in both directions', function () {
    $renewal = Proposal::factory()->create(['previous_proposal_id' => $this->previous->id, 'internal_project_number' => 'HC-2027-102']);

    Livewire::actingAs($this->user)->test('pages::proposals.show', ['proposal' => $this->previous, 'embedded' => true])
        ->assertSeeHtml('data-test="renewal-chain-next"')
        ->assertSee('HC-2027-102')
        ->assertDontSeeHtml('data-test="renewal-chain-previous"');

    Livewire::actingAs($this->user)->test('pages::proposals.show', ['proposal' => $renewal, 'embedded' => true])
        ->assertSeeHtml('data-test="renewal-chain-previous"')
        ->assertSee('HC-2026-410');
})->skip('Removed with the project page (spec 2026-12-09): the renewal chain was drawn only in the embedded proposal view');

test('a proposal outside any chain shows no chain', function () {
    Livewire::actingAs($this->user)->test('pages::proposals.show', ['proposal' => $this->previous, 'embedded' => true])
        ->assertDontSeeHtml('data-test="renewal-chain"');
})->skip('Removed with the project page (spec 2026-12-09): the renewal chain was drawn only in the embedded proposal view');

test('a removed predecessor shows as removed and the renewal survives', function () {
    $renewal = Proposal::factory()->create(['previous_proposal_id' => $this->previous->id]);
    Activity::query()->create([
        'actor_id' => $this->user->id,
        'subject_type' => 'proposal',
        'subject_id' => $renewal->id,
        'module' => 'proposals',
        'event' => 'proposal.created',
        'changes' => [],
        'properties' => ['renewed_from' => $this->previous->id],
    ]);

    DB::table('proposals')->where('id', $this->previous->id)->delete();

    Livewire::actingAs($this->user)->test('pages::proposals.show', ['proposal' => $renewal, 'embedded' => true])
        ->assertSeeHtml('data-test="renewal-chain-removed"');

    expect(DB::table('proposals')->where('id', $renewal->id)->value('previous_proposal_id'))->toBeNull();
})->skip('Removed with the project page (spec 2026-12-09): the renewal chain was drawn only in the embedded proposal view');

test('the project page lists its funding history oldest first without amounts', function () {
    $renewal = Activity::withoutRecording(function (): Proposal {
        $proposal = Proposal::factory()->create([
            'name' => 'Winter Shelter 2027',
            'internal_project_number' => 'HC-2027-103',
            'planned_date_begin' => '2027-01-01',
            'planned_date_end' => '2027-12-31',
            'previous_proposal_id' => $this->previous->id,
            'requested_budget' => '555555.00',
            'requested_currency' => Currency::Usd,
        ]);

        return $proposal;
    });

    $page = Livewire::actingAs($this->user)->test('pages::projects.show', ['project' => $this->row->slug])->set('tab', 'proposals');

    expect($page->get('fundingHistory')->pluck('id')->all())->toBe([$this->previous->id, $renewal->id]);

    $page->assertSee('Funding history')
        ->assertSee('Hope Donor')
        ->assertSee('Renews HC-2026-410')
        ->assertDontSee('987654')
        ->assertDontSee('555555');
})->skip('Removed with the project page (spec 2026-12-09): the project page and its funding history tab are gone.');

test('the funding history is a fixed number of queries', function () {
    $count = function (): int {
        $page = Livewire::actingAs($this->user)->test('pages::projects.show', ['project' => $this->row->slug]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->get('fundingHistory');

        return count(DB::getQueryLog());
    };

    $proposal = Proposal::factory()->create(['previous_proposal_id' => $this->previous->id]);
    $before = $count();

    foreach (range(1, 4) as $index) {
        $proposal = Proposal::factory()->create(['previous_proposal_id' => $this->previous->id]);
    }

    expect($count())->toBe($before);
})->skip('Removed with the project page (spec 2026-12-09): the project page and its funding history tab are gone.');
