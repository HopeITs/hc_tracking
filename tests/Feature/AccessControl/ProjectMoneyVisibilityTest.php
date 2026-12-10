<?php

use App\Enums\Currency;
use App\Enums\MediaCollection;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\Media;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\TransfersTracking;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * One place of one proposal: a budget of 731,942 with 123,457 already
 * received, a pending 45,678 transfer and a donor report, figures no other
 * fixture on these pages can produce.
 *
 * @return array{row: ProposalLocation, proposal: Proposal, agreement: DonorProposal, transfer: TransfersTracking, report: DonorReport}
 */
function seedProjectMoneyFixture(): array
{
    // Y-16, D-93: the page reads the money of the ONE proposal behind its row,
    // so the row is built on this fixture's proposal.
    $proposal = Proposal::factory()->running()->create([
        'name' => 'Harbour Clean Water',
        'planned_date_begin' => '2026-06-01',
        'planned_date_end' => '2026-09-30',
    ]);
    $row = placeRow(['proposal_id' => $proposal->id, 'start_date' => '2026-10-01', 'end_date' => '2027-06-30']);

    $fundingDonorId = Donor::factory()->create(['name' => 'Aurora Foundation'])->id;
    Proposal::query()->whereKey($proposal->id)->update(['donor_id' => $fundingDonorId]);
    $agreement = DonorProposal::factory()->create([
        'donor_id' => $fundingDonorId,
        'proposal_id' => $proposal->id,
        'currency' => Currency::Usd,
        'budget' => '731942.00',
    ]);
    TransfersTracking::factory()->received()->create([
        'donor_proposal_id' => $agreement->id,
        'net_amount_received' => '123457.00',
    ]);
    $transfer = TransfersTracking::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'scheduled_date' => '2026-11-01',
        'payment_amount' => '45678.00',
        'amount_received' => '0.00',
        'net_amount_received' => '0.00',
    ]);
    $report = DonorReport::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'title' => 'Quarterly donor narrative',
        'due_on' => '2027-01-15',
    ]);

    return compact('row', 'proposal', 'agreement', 'transfer', 'report');
}

/*
| Project removal (2026-12-09): the project page is gone. A delivery role
| (Managers) opens the funded proposal itself for its centers
| (proposals.view-funded), and the money there stays behind its own
| permissions. A center's files are listed read-only in the proposal's
| documents and download through the proposal's file route.
*/

/**
 * The proposal page of the fixture, with the money, centers and documents
 * sections open.
 */
function moneyProposalPage(string $role, Proposal $proposal): Testable
{
    return Livewire::actingAs(userWithRole($role))->withQueryParams(['ptab' => 'funding'])
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->set('openSections', ['money', 'centers', 'docs']);
}

test('a Managers user sees no funding amounts on the proposal of their center but keeps the proposal and donor names', function () {
    ['proposal' => $proposal] = seedProjectMoneyFixture();

    moneyProposalPage('Managers', $proposal)
        ->assertOk()
        ->assertSee('Harbour Clean Water')
        ->assertSee('Aurora Foundation')
        ->assertDontSee('731,942')
        ->assertDontSee('123,457')
        ->assertDontSee('45,678');
});

test('Financial and General Manager see the amounts on the proposal', function (string $role) {
    ['proposal' => $proposal] = seedProjectMoneyFixture();

    moneyProposalPage($role, $proposal)
        ->assertSee('Aurora Foundation')
        ->assertSee('731,942')
        ->assertSee('123,457');
})->with(['Financial', 'General Manager']);

test('Public Relations Manager sees the agreement on the proposal but not the transfers', function () {
    ['proposal' => $proposal] = seedProjectMoneyFixture();

    // The role holds funding-agreements.view but not transfers.view, so the
    // agreement budget is theirs to see and the received amount is not.
    moneyProposalPage('Public Relations Manager', $proposal)
        ->assertSee('Aurora Foundation')
        ->assertDontSee('123,457');
});

/**
 * A place holding an agreement, an MOU and a photo, all filed on it.
 *
 * @return array{row: ProposalLocation, agreement: Media, mou: Media, photo: Media}
 */
function seedProjectFilesFixture(): array
{
    Storage::fake('local');
    $row = placeRow();
    $file = function (MediaCollection $collection, string $name) use ($row): Media {
        $path = 'media/locations/'.$row->id.'/'.$name;
        Storage::disk('local')->put($path, 'contents of '.$name);

        return Media::factory()->inCollection($collection)->create([
            'mediable_type' => 'proposal_location',
            'mediable_id' => $row->id,
            'path' => $path,
            'original_name' => $name,
        ]);
    };

    return [
        'row' => $row,
        'agreement' => $file(MediaCollection::Agreement, 'signed-agreement.pdf'),
        'mou' => $file(MediaCollection::Mou, 'signed-mou.pdf'),
        'photo' => $file(MediaCollection::Photo, 'site-visit.pdf'),
    ];
}

test('a Managers user is not shown a center\'s funding paper in the proposal documents', function () {
    ['row' => $row] = seedProjectFilesFixture();

    $page = moneyProposalPage('Managers', $row->proposal)
        ->assertSee('site-visit.pdf')
        ->assertDontSee('signed-agreement.pdf')
        ->assertDontSee('signed-mou.pdf');

    expect($page->instance()->centerFiles->pluck('original_name')->all())->toBe(['site-visit.pdf']);
});

test('Financial sees a center\'s agreement and MOU files and counts them', function () {
    ['row' => $row] = seedProjectFilesFixture();

    $page = moneyProposalPage('Financial', $row->proposal)
        ->assertSee('signed-agreement.pdf')
        ->assertSee('signed-mou.pdf')
        ->assertSee('site-visit.pdf');

    expect($page->instance()->centerFiles)->toHaveCount(3);
});

test('the project directory card counts funding paper only for viewers of funding agreements', function () {
    ['row' => $row] = seedProjectFilesFixture();
    $fileCount = fn (string $role): int => Livewire::actingAs(userWithRole($role))
        ->test('pages::projects.index')
        ->instance()
        ->projects
        ->firstWhere('id', $row->id)
        ->media_count;

    expect($fileCount('Managers'))->toBe(1)
        ->and($fileCount('Financial'))->toBe(3);
})->skip('Removed with the project page (spec 2026-12-09): the Projects directory and its file counts are gone');

test('a Managers user cannot edit, delete, or file a document into the funding paper categories', function () {
    ['row' => $row, 'agreement' => $agreement, 'photo' => $photo] = seedProjectFilesFixture();
    $fresh = fn () => Livewire::actingAs(userWithRole('Managers'))->test('pages::projects.show', ['project' => $row->slug]);

    $fresh()->call('openEditFileModal', $agreement->id)->assertForbidden();
    $fresh()->call('confirmDeleteFile', $agreement->id)->assertForbidden();

    $fresh()->call('openCreateFileModal')
        ->set('newFile', validUpload('sneaky.pdf', 100))
        ->set('fileCategory', MediaCollection::Mou->value)
        ->call('saveFile')
        ->assertForbidden();

    $fresh()->call('openEditFileModal', $photo->id)
        ->set('fileCategory', MediaCollection::Agreement->value)
        ->call('saveFile')
        ->assertForbidden();

    expect(Media::query()->where('mediable_type', 'proposal_location')->count())->toBe(3)
        ->and($photo->fresh()->collection)->toBe(MediaCollection::Photo)
        ->and($agreement->fresh())->not->toBeNull();

    $fresh()->call('openCreateFileModal')
        ->set('newFile', validUpload('allowed.pdf', 100))
        ->set('fileCategory', MediaCollection::Photo->value)
        ->call('saveFile')
        ->assertHasNoErrors();

    expect(Media::query()->where('original_name', 'allowed.pdf')->exists())->toBeTrue();
})->skip('Removed with the project page (spec 2026-12-09): a center\'s files can no longer be added, edited or deleted by anyone (decision 8)');

test('General Manager may still edit and delete funding paper on a project', function () {
    ['row' => $row, 'agreement' => $agreement] = seedProjectFilesFixture();

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $row->slug])
        ->call('confirmDeleteFile', $agreement->id)
        ->assertOk()
        ->call('deleteFile')
        ->assertOk();

    expect(Media::query()->find($agreement->id))->toBeNull();
})->skip('Removed with the project page (spec 2026-12-09): a center\'s files can no longer be edited or deleted (decision 8)');

test('a center file download refuses funding paper to a Managers user and serves it to Financial', function () {
    ['row' => $row, 'agreement' => $agreement, 'mou' => $mou, 'photo' => $photo] = seedProjectFilesFixture();
    $manager = userWithRole('Managers');
    $download = fn ($media): string => route('proposals.files.download', [$row->proposal, $media]);

    $this->actingAs($manager)->get($download($agreement))->assertForbidden();
    $this->actingAs($manager)->get($download($mou))->assertForbidden();
    $this->actingAs($manager)->get($download($photo))->assertOk();

    $this->actingAs(userWithRole('Financial'))->get($download($agreement))->assertOk();
});

test('the projects directory shows committed budgets in every view only to viewers of funding agreements, and keeps the donor and proposal names', function (string $view) {
    ['row' => $row] = seedProjectMoneyFixture();

    $managers = Livewire::actingAs(userWithRole('Managers'))
        ->test('pages::projects.index')
        ->set('view', $view)
        ->assertOk()
        ->assertDontSee('731,942')
        ->assertDontSee('Committed funding');

    expect($managers->instance()->committedFunding)->toBe([])
        ->and($managers->instance()->fundingByProject[$row->id])->toMatchArray([
            'currencies' => [],
            'donors' => ['Aurora Foundation'],
            'proposals' => ['Harbour Clean Water'],
        ]);

    if ($view === 'list') {
        $managers->assertSee('Aurora Foundation')->assertSee('Harbour Clean Water');
    }

    $financial = Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::projects.index')
        ->set('view', $view)
        ->assertSee('731,942');

    expect($financial->instance()->committedFunding)->toBe(['USD' => 731942.0]);
})->with(['list', 'timeline'])->skip('Removed with the project page (spec 2026-12-09): the Projects directory and its committed funding figures are gone');

test('the projects directory keeps the beneficiaries figure when the committed funding figure is hidden', function () {
    seedProjectMoneyFixture();

    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::projects.index')
        ->assertSee(__('projects.tile_beneficiaries'))
        ->assertDontSee(__('projects.tile_committed_funding'));
})->skip('Removed with the project page (spec 2026-12-09): the Projects directory and its tiles are gone');

test('the project page loads no budget pivot for a viewer without funding agreements', function () {
    ['row' => $row] = seedProjectMoneyFixture();

    $proposal = Livewire::actingAs(userWithRole('Managers'))
        ->test('pages::projects.show', ['project' => $row->slug])
        ->instance()
        ->attachedProposals
        ->first();

    expect($proposal->relationLoaded('donors'))->toBeFalse()
        ->and($proposal->donorNames->pluck('name')->all())->toBe(['Aurora Foundation'])
        ->and($proposal->donorNames->first()->pivot->getAttributes())->not->toHaveKey('budget');
})->skip('Removed with the project page (spec 2026-12-09): the center page and its attached proposals reading are gone; the proposal page\'s money is covered above');
