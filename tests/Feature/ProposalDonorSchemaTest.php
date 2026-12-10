<?php

use App\Actions\FundingAgreements\SaveFundingAgreement;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\Proposal;
use App\Models\User;
use Database\Seeders\CoreDataSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

test('a proposal carries its donor and the lifecycle columns', function () {
    $donorId = insertDonor();
    $id = insertProposal(donorId: $donorId);

    $proposal = DB::table('proposals')->find($id);

    expect($proposal->donor_id)->toBe($donorId)
        ->and($proposal->requested_budget)->toBeNull()
        ->and($proposal->requested_currency)->toBeNull()
        ->and($proposal->status_remind_on)->toBeNull()
        ->and($proposal->approval_note)->toBeNull()
        ->and($proposal->final_report_accepted_on)->toBeNull()
        ->and($proposal->final_report_accepted_by)->toBeNull()
        ->and($proposal->previous_proposal_id)->toBeNull();
});

test('a proposal cannot exist without a donor', function () {
    expect(fn () => DB::table('proposals')->insert([
        'name' => 'No donor',
        'slug' => 'no-donor',
        'internal_project_number' => 'HC-2026-777',
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('a donor with a proposal cannot be deleted', function () {
    $donorId = insertDonor();
    insertProposal(donorId: $donorId);

    expect(fn () => DB::table('donors')->where('id', $donorId)->delete())->toThrow(QueryException::class);
});

test('a proposal accepts only one funding agreement', function () {
    $donorId = insertDonor();
    $proposalId = insertProposal(donorId: $donorId);
    insertDonorProposal($donorId, $proposalId);

    expect(fn () => insertDonorProposal($donorId, $proposalId))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('an agreement cannot name a donor other than its proposal\'s', function () {
    $proposalId = insertProposal(donorId: insertDonor('UNICEF'));

    expect(fn () => DB::table('donor_proposal')->insert([
        'donor_id' => insertDonor('GIZ'),
        'proposal_id' => $proposalId,
        'budget' => '1000.00',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('the donor of a proposal with an agreement cannot change', function () {
    $donorId = insertDonor();
    $proposalId = insertProposal(donorId: $donorId);
    insertDonorProposal($donorId, $proposalId);

    expect(fn () => DB::table('proposals')->where('id', $proposalId)->update(['donor_id' => insertDonor('GIZ')]))
        ->toThrow(QueryException::class);

    expect(DB::table('proposals')->find($proposalId)->donor_id)->toBe($donorId);
});

test('the unique index and the composite foreign key exist under their names', function () {
    $database = DB::connection()->getDatabaseName();

    $indexes = DB::table('information_schema.statistics')
        ->where('table_schema', $database)
        ->whereIn('index_name', ['proposals_id_donor_id_unique', 'donor_proposal_proposal_id_unique'])
        ->select('index_name as name')
        ->pluck('name')
        ->unique()
        ->values()
        ->all();

    $foreignKey = DB::table('information_schema.referential_constraints')
        ->where('constraint_schema', $database)
        ->where('constraint_name', 'donor_proposal_proposal_donor_foreign')
        ->first();

    expect($indexes)->toEqualCanonicalizing(['proposals_id_donor_id_unique', 'donor_proposal_proposal_id_unique'])
        ->and($foreignKey)->not->toBeNull()
        ->and(strtoupper($foreignKey->delete_rule ?? $foreignKey->DELETE_RULE))->toBe('RESTRICT')
        ->and(strtoupper($foreignKey->update_rule ?? $foreignKey->UPDATE_RULE))->toBe('RESTRICT');
});

test('target beneficiaries on a location row is nullable and reads as an integer', function () {
    $row = placeRow(['target_beneficiaries' => null]);

    expect($row->fresh()->target_beneficiaries)->toBeNull();

    $row->update(['target_beneficiaries' => '120']);

    expect($row->fresh()->target_beneficiaries)->toBe(120);
});

test('donors default to not internal and the internal donor is seeded once', function () {
    expect(Donor::factory()->create()->refresh()->is_internal)->toBeFalse();

    $this->seed(CoreDataSeeder::class);
    $this->seed(CoreDataSeeder::class);

    $internal = Donor::query()->where('is_internal', true)->get();

    expect($internal)->toHaveCount(1)
        ->and($internal->first()->name)->toBe('تمويل ذاتي — Hope')
        ->and($internal->first()->isInternal())->toBeTrue();
});

test('working days is a nullable JSON list that casts to an array', function () {
    $untouched = placeRow(['working_days' => null]);

    expect($untouched->fresh()->working_days)->toBeNull();

    $row = placeRow(['working_days' => [7, 1, 2, 3, 4]]);

    expect($row->fresh()->working_days)->toBe([7, 1, 2, 3, 4]);
});

test('location rows carry the working days column', function () {
    expect(Schema::hasColumn('proposal_locations', 'working_days'))->toBeTrue();
});

test('a requested budget never reaches the activity log', function () {
    $proposal = Proposal::factory()->create();

    $this->actingAs(User::factory()->role('Financial')->create());

    $proposal->update(['name' => 'Renamed proposal', 'requested_budget' => '987654.32', 'requested_currency' => 'USD']);

    $logged = Activity::query()->where('subject_type', 'proposal')->get()->toJson();

    expect($logged)->toContain('Renamed proposal')
        ->not->toContain('requested_budget')
        ->not->toContain('987654');
});

test('a place\'s funding source is its proposal once a donor approved it, with its donor and no budget for a non-money viewer', function () {
    $sources = function (ProposalStatus $status, string $name): Collection {
        $proposal = Proposal::factory()->create(['name' => $name]);
        $row = placeRow(['proposal_id' => $proposal->id]);
        DB::table('proposals')->where('id', $proposal->id)->update(['status' => $status->value]);

        return Livewire::actingAs(userWithRole('Managers'))
            ->test('pages::projects.show', ['project' => $row->slug])
            ->instance()->fundingSources;
    };

    $approved = $sources(ProposalStatus::Approved, 'Approved one');

    expect($approved->pluck('name')->all())->toBe(['Approved one'])
        ->and($approved->first()->relationLoaded('donor'))->toBeTrue()
        ->and($approved->first()->getAttributes())->not->toHaveKey('requested_budget')
        ->and($approved->first()->relationLoaded('donorProposals'))->toBeFalse()
        ->and($sources(ProposalStatus::Active, 'Active one')->pluck('name')->all())->toBe(['Active one'])
        ->and($sources(ProposalStatus::ProposalDraft, 'Draft one'))->toBeEmpty();
})->skip('Removed with the project page (spec 2026-12-09): the center page and its fundingSources reading are gone; a center\'s funding is its proposal\'s, shown on the proposal page');

test('a funded proposal shows its donor to a delivery role that opens it for its centers, but the amounts only to money holders', function () {
    // 2026-12-09: the project page's funding sources panel is gone; a
    // delivery role opens the funded proposal itself (proposals.view-funded).
    $proposal = Proposal::factory()->create(['name' => 'Harbour Clean Water', 'donor_id' => Donor::factory()->create(['name' => 'Aurora Foundation'])]);
    placeRow(['proposal_id' => $proposal->id]);
    DB::table('proposals')->where('id', $proposal->id)->update(['status' => ProposalStatus::Approved->value]);
    DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => '731942.00']);

    Livewire::actingAs(userWithRole('Managers'))->withQueryParams(['ptab' => 'funding'])
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertOk()
        ->assertSee('Aurora Foundation')
        ->assertDontSee('731,942');

    Livewire::actingAs(userWithRole('Financial'))->withQueryParams(['ptab' => 'funding'])
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertSee('Aurora Foundation')
        ->assertSee('731,942');
});

test('creating a proposal requires a donor', function () {
    $user = User::factory()->role('Financial')->create();
    $donor = Donor::factory()->create();

    $form = Livewire::actingAs($user)
        ->test('pages::proposals.index')
        ->call('openCreateModal')
        ->set('name', 'Donorless')
        ->set('internalProjectNumber', 'HC-2026-044')
        ->set('plannedDateBegin', '2026-01-01')
        ->set('plannedDateEnd', '2026-12-31')
        ->call('saveProposal')
        ->assertHasErrors(['donorId'])
        ->assertSee('Choose the donor.');

    expect(Proposal::query()->where('name', 'Donorless')->exists())->toBeFalse();

    $form->set('donorId', (string) $donor->id)->set('locations.0', proposalPlaceRow())->call('saveProposal')->assertHasNoErrors();

    expect(Proposal::query()->where('name', 'Donorless')->sole()->donor_id)->toBe($donor->id);
});

test('an agreement takes its donor from the proposal, never from the request', function () {
    $proposal = Proposal::factory()->running()->create();
    $other = Donor::factory()->create();

    $this->actingAs(User::factory()->role('Financial')->create());

    $agreement = app(SaveFundingAgreement::class)->handle(null, [
        'agreementDonorId' => (string) $other->id,
        'agreementProposalId' => (string) $proposal->id,
        'budget' => '1000.00',
        'agreementCurrency' => 'USD',
        'externalProjectNumber' => '',
    ]);

    expect($agreement->donor_id)->toBe($proposal->donor_id);
});
