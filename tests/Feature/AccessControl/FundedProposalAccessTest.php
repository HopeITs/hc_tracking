<?php

use App\Enums\MediaCollection;
use App\Enums\ProposalStatus;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\Media;
use App\Models\Proposal;
use App\Models\TransfersTracking;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Decision 9 of the project removal (2026-12-09): the delivery roles that
| held projects.view (Team Member, Media Team, MEAL, Managers) open a
| proposal once the donor has approved it, through proposals.view-funded,
| because its centers now live on the proposal page. Every other role holds
| it too but already opens every proposal through proposals.view. Drafts and
| the fundraising pipeline stay with proposals.view, and the money on the
| page stays behind its own permissions.
*/

dataset('delivery roles', ['Team Member', 'Media Team', 'MEAL', 'Managers']);

/**
 * A proposal the donor approved, funded by one agreement of 731,942 with
 * 123,457 received, and a signed agreement and a concept note filed on it:
 * figures and file names no other fixture produces.
 *
 * @return array{proposal: Proposal, agreementFile: Media, noteFile: Media}
 */
function fundedProposalWithMoney(): array
{
    Storage::fake('local');
    $donor = Donor::factory()->create(['name' => 'Aurora Foundation']);
    $proposal = Proposal::factory()->running()->create(['name' => 'Harbour Clean Water', 'donor_id' => $donor->id]);
    $agreement = DonorProposal::factory()->create([
        'donor_id' => $donor->id,
        'proposal_id' => $proposal->id,
        'budget' => '731942.00',
    ]);
    TransfersTracking::factory()->received()->create([
        'donor_proposal_id' => $agreement->id,
        'net_amount_received' => '123457.00',
    ]);

    $file = function (MediaCollection $collection, string $name) use ($proposal): Media {
        Storage::disk('local')->put('media/'.$name, 'content');

        return Media::factory()->inCollection($collection)->create([
            'mediable_type' => 'proposal',
            'mediable_id' => $proposal->id,
            'type' => 'pdf',
            'path' => 'media/'.$name,
            'original_name' => $name,
        ]);
    };

    return [
        'proposal' => $proposal,
        'agreementFile' => $file(MediaCollection::Agreement, 'signed-agreement.pdf'),
        'noteFile' => $file(MediaCollection::Proposal, 'concept-note.pdf'),
    ];
}

test('a delivery role opens a proposal the donor approved and is refused a draft', function (string $role) {
    $user = userWithRole($role);

    $this->actingAs($user)->get(route('proposals.show', Proposal::factory()->create(['status' => ProposalStatus::ConceptNote])))->assertForbidden();
    $this->actingAs($user)->get(route('proposals.show', Proposal::factory()->running()->create()))->assertOk();
})->with('delivery roles');

test('proposals.view-funded opens exactly the statuses the donor approved', function (ProposalStatus $status) {
    $proposal = Proposal::factory()->create(['status' => $status]);

    expect(Gate::forUser(userWithRole('Team Member'))->allows('view', $proposal))->toBe($status->isApprovedByDonor());
})->with(ProposalStatus::cases());

test('a proposal read without its status is still judged by its stored status', function () {
    $funded = Proposal::factory()->running()->create();
    $draft = Proposal::factory()->create(['status' => ProposalStatus::ProposalDraft]);
    $teamMember = userWithRole('Team Member');

    expect(Gate::forUser($teamMember)->allows('view', Proposal::query()->select(['id', 'name'])->findOrFail($funded->id)))->toBeTrue()
        ->and(Gate::forUser($teamMember)->allows('view', Proposal::query()->select(['id', 'name'])->findOrFail($draft->id)))->toBeFalse();
});

test('without proposals.view-funded a funded proposal stays closed', function () {
    $funded = Proposal::factory()->running()->create();
    $teamMember = userWithRole('Team Member');
    $teamMember->roles->first()->revokePermissionTo('proposals.view-funded');

    $this->actingAs($teamMember->fresh())->get(route('proposals.show', $funded))->assertForbidden();
});

test('the proposal register stays closed to the delivery roles', function (string $role) {
    $this->actingAs(userWithRole($role))->get(route('proposals.index'))->assertForbidden();
})->with('delivery roles');

test('a delivery role sees no money, no money section and no funding paper on a funded proposal', function (string $role) {
    ['proposal' => $proposal] = fundedProposalWithMoney();

    $page = Livewire::actingAs(userWithRole($role))
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertOk()
        ->assertSee('Harbour Clean Water')
        ->assertDontSee('731,942')
        ->assertDontSee('123,457')
        ->assertDontSee('signed-agreement.pdf')
        ->assertDontSeeHtml('data-section="money"');

    expect(collect($page->instance()->sections)->pluck('key')->all())->not->toContain('money');
})->with('delivery roles');

test('Financial still sees the money section and the agreement on the same proposal', function () {
    ['proposal' => $proposal] = fundedProposalWithMoney();

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertSeeHtml('data-section="money"')
        ->assertSee('731,942');
});

test('a delivery role downloads an ordinary file of a funded proposal but not its signed agreement', function () {
    ['proposal' => $proposal, 'agreementFile' => $agreementFile, 'noteFile' => $noteFile] = fundedProposalWithMoney();
    $teamMember = userWithRole('Team Member');

    $this->actingAs($teamMember)->get(route('proposals.files.download', [$proposal, $noteFile]))->assertOk();
    $this->actingAs($teamMember)->get(route('proposals.files.download', [$proposal, $agreementFile]))->assertForbidden();
});
