<?php

use App\Actions\Locations\DeleteCenter;
use App\Actions\Locations\SaveCenter;
use App\Actions\Locations\SaveLocationDetails;
use App\Enums\AssignmentStatus;
use App\Enums\ProposalChangeRequestStatus;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalLocation;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| The Centers page writes a center (a proposal_locations row) through the
| proposal form's own path (spec 2026-12-09 §3.3): SaveProposal before the
| donor's approval, a change request after it. No review slot is held, so a
| request's reviews are born skipped.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->city = insertHrCity('Aleppo', 'حلب');
    $this->otherCity = insertHrCity('Homs', 'حمص');
    $this->centerA = insertHrCenter($this->city, 'Center A', 'المركز أ');
    $this->centerB = insertHrCenter($this->city, 'Center B', 'المركز ب');
    $this->homsCenter = insertHrCenter($this->otherCity, 'Center H', 'المركز ح');
    $this->responsible = insertHrEmployee($this->city);
    $this->otherResponsible = insertHrEmployee($this->city, 'Lina', 'Saleh', 'لينا', 'صالح');
    $this->program = Program::factory()->create();
    $this->otherProgram = Program::factory()->create();

    $this->financial = userWithRole('Financial');
    $this->actingAs($this->financial);

    $this->draft = Proposal::factory()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $this->row = centerRowOn($this->draft);
});

function centerRowOn(Proposal $proposal, array $attributes = []): ProposalLocation
{
    $row = Activity::withoutRecording(fn (): ProposalLocation => ProposalLocation::factory()->create([
        'proposal_id' => $proposal->id,
        'city_id' => test()->city,
        'program_id' => test()->program->id,
        'responsible_employee_id' => test()->responsible,
        'target_beneficiaries' => 100,
        'sort' => 0,
        ...$attributes,
    ]));
    $row->centers()->create(['center_id' => test()->centerA]);

    return $row->fresh();
}

/**
 * The Centers page's form data for SaveCenter, with overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function centerData(array $overrides = []): array
{
    return [
        'proposal_id' => test()->draft->id,
        'city_id' => test()->city,
        'program_id' => test()->program->id,
        'city_wide' => false,
        'center_ids' => [test()->centerA],
        'responsible_employee_id' => test()->responsible,
        'is_new' => false,
        'target_beneficiaries' => 100,
        'target_men' => null,
        'target_women' => null,
        'target_boys' => null,
        'target_girls' => null,
        ...$overrides,
    ];
}

/**
 * @return array<string, list<string>>
 */
function centerErrors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('The center change was not refused.');
}

function saveCenter(?ProposalLocation $row, array $data, ?User $actor = null): mixed
{
    return app(SaveCenter::class)->handle($row, $data, $actor ?? test()->financial);
}

test('a center added to an unapproved proposal is saved and its responsible is asked to accept', function () {
    $outcome = saveCenter(null, centerData([
        'program_id' => $this->otherProgram->id,
        'center_ids' => [$this->centerB],
        'responsible_employee_id' => $this->otherResponsible,
        'target_beneficiaries' => 60,
        'target_men' => 10,
        'target_women' => 20,
        'target_boys' => 15,
        'target_girls' => 15,
    ]));

    $saved = $outcome->center;

    expect($outcome->wasRequested())->toBeFalse()
        ->and($saved)->not->toBeNull()
        ->and($saved->proposal_id)->toBe($this->draft->id)
        ->and($saved->program_id)->toBe($this->otherProgram->id)
        ->and($saved->centerIds())->toBe([$this->centerB])
        ->and($saved->target_beneficiaries)->toBe(60)
        ->and([$saved->target_men, $saved->target_women, $saved->target_boys, $saved->target_girls])->toBe([10, 20, 15, 15])
        ->and($saved->currentAssignment('responsible_employee_id')?->status)->toBe(AssignmentStatus::Pending)
        ->and($this->draft->locations()->count())->toBe(2);

    $activity = Activity::query()->where('event', 'proposal.locations_changed')->sole();

    expect($activity->properties)->toMatchArray(['added' => 1, 'removed' => 0, 'changed' => 0]);
});

test('a center added to an approved proposal raises a change request and writes no row', function () {
    $approved = Proposal::factory()->running()->create();
    centerRowOn($approved);

    $outcome = saveCenter(null, centerData([
        'proposal_id' => $approved->id,
        'program_id' => $this->otherProgram->id,
        'center_ids' => [$this->centerB],
        'target_beneficiaries' => null,
        'reason' => 'The donor added a second program here.',
    ]));

    $request = ProposalChangeRequest::query()->sole();

    expect($outcome->wasRequested())->toBeTrue()
        ->and($outcome->center)->toBeNull()
        ->and($outcome->changeRequestId)->toBe($request->id)
        ->and($request->status)->toBe(ProposalChangeRequestStatus::Pending)
        ->and($request->payload['locations'])->toHaveCount(2)
        ->and($approved->locations()->count())->toBe(1);
});

test('a change request needs its reason', function () {
    $approved = Proposal::factory()->running()->create();
    centerRowOn($approved);

    $errors = centerErrors(fn () => saveCenter(null, centerData(['proposal_id' => $approved->id, 'program_id' => $this->otherProgram->id, 'target_beneficiaries' => null])));

    expect($errors)->toHaveKey('reason')
        ->and(ProposalChangeRequest::query()->count())->toBe(0);
});

test('a center keeps its id when its centers, responsible and numbers change', function () {
    $outcome = saveCenter($this->row, centerData([
        'center_ids' => [$this->centerA, $this->centerB],
        'responsible_employee_id' => $this->otherResponsible,
        'target_beneficiaries' => 140,
        'target_men' => 40,
        'target_women' => 50,
        'target_boys' => 25,
        'target_girls' => 25,
    ]));

    $saved = $outcome->center;

    expect($saved->id)->toBe($this->row->id)
        ->and($saved->centerIds())->toBe([$this->centerA, $this->centerB])
        ->and($saved->responsible_employee_id)->toBe($this->otherResponsible)
        ->and($saved->currentAssignment('responsible_employee_id')?->employee_id)->toBe($this->otherResponsible)
        ->and($saved->currentAssignment('responsible_employee_id')?->status)->toBe(AssignmentStatus::Pending)
        ->and($saved->target_beneficiaries)->toBe(140)
        ->and($saved->target_girls)->toBe(25);
});

test('a center moved to another city and program is the form\'s new row', function () {
    $outcome = saveCenter($this->row, centerData([
        'city_id' => $this->otherCity,
        'program_id' => $this->otherProgram->id,
        'center_ids' => [$this->homsCenter],
        'target_beneficiaries' => 80,
    ]));

    $saved = $outcome->center;

    expect($saved->city_id)->toBe($this->otherCity)
        ->and($saved->program_id)->toBe($this->otherProgram->id)
        ->and($saved->centerIds())->toBe([$this->homsCenter])
        ->and($saved->target_beneficiaries)->toBe(80)
        ->and($this->draft->locations()->count())->toBe(1)
        ->and(ProposalLocation::query()->whereKey($this->row->id)->exists())->toBeFalse();
});

test('a change to a center of an approved proposal is requested and nothing moves', function () {
    $approved = Proposal::factory()->running()->create();
    $row = centerRowOn($approved);

    $outcome = saveCenter($row, centerData([
        'proposal_id' => $approved->id,
        'center_ids' => [$this->centerB],
        'target_beneficiaries' => 150,
        'reason' => 'The donor moved the activity to Center B.',
    ]));

    $request = ProposalChangeRequest::query()->sole();

    expect($outcome->changeRequestId)->toBe($request->id)
        ->and($outcome->center)->toBeNull()
        ->and(array_column($request->changes, 'field'))->toEqualCanonicalizing(['beneficiaries', 'locations'])
        ->and($row->fresh()->centerIds())->toBe([$this->centerA])
        ->and($row->fresh()->target_beneficiaries)->toBe(100);
});

test('the split and a new center\'s numbers cannot ride a change request', function () {
    $approved = Proposal::factory()->running()->create();
    $row = centerRowOn($approved);

    $splitErrors = centerErrors(fn () => saveCenter($row, centerData(['proposal_id' => $approved->id, 'target_men' => 5, 'reason' => 'The donor split the figure.'])));
    $newErrors = centerErrors(fn () => saveCenter(null, centerData(['proposal_id' => $approved->id, 'program_id' => $this->otherProgram->id, 'target_beneficiaries' => 30, 'reason' => 'The donor added a program here.'])));

    expect($splitErrors['target_men'])->toBe([__('centers.crud.split_after_approval')])
        ->and($newErrors['target_beneficiaries'])->toBe([__('centers.crud.new_center_beneficiaries_later')])
        ->and(ProposalChangeRequest::query()->count())->toBe(0);
});

test('the form\'s place rules refuse a center', function (Closure $data, string $field, string $message) {
    $errors = centerErrors(fn () => saveCenter(null, $data()));

    expect($errors[$field])->toBe([__($message)])
        ->and($this->draft->locations()->count())->toBe(1);
})->with([
    'the same city and program twice' => [fn () => centerData(['center_ids' => [test()->centerB]]), 'city_id', 'proposals.location_city_duplicate'],
    'an HR center of another city' => [fn () => centerData(['program_id' => test()->otherProgram->id, 'center_ids' => [test()->homsCenter]]), 'center_ids', 'proposals.location_center_not_in_city'],
    'field work with centers' => [fn () => centerData(['program_id' => test()->otherProgram->id, 'city_wide' => true, 'center_ids' => [test()->centerB]]), 'center_ids', 'proposals.location_city_wide_has_centers'],
]);

test('a duplicate place found on an earlier row lands on the city', function () {
    $second = centerRowOn($this->draft, ['program_id' => $this->otherProgram->id, 'sort' => 1]);

    $errors = centerErrors(fn () => saveCenter($second, centerData(['program_id' => $this->program->id])));

    expect($errors['city_id'])->toBe([__('proposals.location_city_duplicate')])
        ->and($second->fresh()->program_id)->toBe($this->otherProgram->id);
});

test('a center of an unapproved proposal is deleted through the form', function () {
    $second = centerRowOn($this->draft, ['program_id' => $this->otherProgram->id, 'sort' => 1]);

    $outcome = app(DeleteCenter::class)->handle($second, $this->financial);

    expect($outcome->center)->toBeNull()
        ->and($outcome->wasRequested())->toBeFalse()
        ->and(ProposalLocation::query()->whereKey($second->id)->exists())->toBeFalse()
        ->and(ProposalLocation::query()->whereKey($this->row->id)->exists())->toBeTrue()
        ->and(Activity::query()->where('event', 'proposal.locations_changed')->sole()->properties)->toMatchArray(['added' => 0, 'removed' => 1, 'changed' => 0]);
});

test('a center with targets is not deleted', function () {
    $second = centerRowOn($this->draft, ['program_id' => $this->otherProgram->id, 'sort' => 1]);
    insertPlanIndicator(insertIndicator(insertResult()), 'proposal', $this->draft->id, $second->id);

    $errors = centerErrors(fn () => app(DeleteCenter::class)->handle($second, $this->financial));

    expect($errors['center'])->toBe([__('proposals.location_has_targets')])
        ->and(ProposalLocation::query()->whereKey($second->id)->exists())->toBeTrue();
});

test('a center of an approved proposal is stopped, never deleted', function () {
    $approved = Proposal::factory()->running()->create();
    $row = centerRowOn($approved);
    centerRowOn($approved, ['program_id' => $this->otherProgram->id, 'sort' => 1]);

    $errors = centerErrors(fn () => app(DeleteCenter::class)->handle($row, $this->financial, 'Closed.'));

    expect($errors['center'])->toBe([__('centers.crud.stop_instead')])
        ->and(DeleteCenter::canDelete($this->financial, $row))->toBeFalse()
        ->and(ProposalLocation::query()->whereKey($row->id)->exists())->toBeTrue()
        ->and(ProposalChangeRequest::query()->count())->toBe(0);
});

test('who may manage centers follows the proposal form', function (string $role, bool $onDraft, bool $onApproved) {
    $user = userWithRole($role);
    centerRowOn($this->draft, ['program_id' => $this->otherProgram->id, 'sort' => 1]);
    $approved = Proposal::factory()->running()->create();
    $approvedRow = centerRowOn($approved);

    expect(SaveCenter::canCreateOn($user, $this->draft))->toBe($onDraft)
        ->and(SaveCenter::canChange($user, $this->row))->toBe($onDraft)
        ->and(DeleteCenter::canDelete($user, $this->row))->toBe($onDraft)
        ->and(SaveCenter::canCreateOn($user, $approved))->toBe($onApproved)
        ->and(SaveCenter::canChange($user, $approvedRow))->toBe($onApproved);
})->with([
    'Financial' => ['Financial', true, true],
    'Public Relations' => ['Public Relations', true, true],
    'Team Member' => ['Team Member', false, false],
    // Managers see only approved proposals and cannot ask for a change today.
    'Managers' => ['Managers', false, false],
]);

test('a user who may not manage centers is refused by every action', function (string $role) {
    $user = userWithRole($role);
    $this->actingAs($user);

    expect(fn () => saveCenter(null, centerData(['program_id' => $this->otherProgram->id]), $user))->toThrow(AuthorizationException::class)
        ->and(fn () => saveCenter($this->row, centerData(['target_beneficiaries' => 5]), $user))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteCenter::class)->handle($this->row, $user))->toThrow(AuthorizationException::class);

    expect($this->draft->locations()->count())->toBe(1)
        ->and($this->row->fresh()->target_beneficiaries)->toBe(100);
})->with(['Team Member', 'Managers']);

test('a payroll proposal takes no center', function () {
    $payroll = Proposal::factory()->payroll()->create();

    expect(SaveCenter::canCreateOn($this->financial, $payroll))->toBeFalse()
        ->and(fn () => saveCenter(null, centerData(['proposal_id' => $payroll->id])))->toThrow(AuthorizationException::class);
});

test('a center of another proposal is never changed through this one', function () {
    $other = Proposal::factory()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $foreign = centerRowOn($other);

    expect(fn () => saveCenter($foreign, centerData(['target_beneficiaries' => 7])))->toThrow(ModelNotFoundException::class);

    expect($foreign->fresh()->target_beneficiaries)->toBe(100)
        ->and($this->row->fresh()->target_beneficiaries)->toBe(100);
});

test('Delete is offered only for a center that can go', function () {
    $second = centerRowOn($this->draft, ['program_id' => $this->otherProgram->id, 'sort' => 1]);

    expect(DeleteCenter::canDelete($this->financial, $second))->toBeTrue();

    insertPlanIndicator(insertIndicator(insertResult()), 'proposal', $this->draft->id, $second->id);

    expect(DeleteCenter::canDelete($this->financial, $second->fresh()))->toBeFalse()
        ->and(DeleteCenter::canDelete($this->financial, $this->row))->toBeTrue();

    $alone = Proposal::factory()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $onlyRow = centerRowOn($alone);

    expect(DeleteCenter::canDelete($this->financial, $onlyRow))->toBeFalse()
        ->and(centerErrors(fn () => app(DeleteCenter::class)->handle($onlyRow, $this->financial))['center'])->toBe([__('proposals.locations_required')])
        ->and(ProposalLocation::query()->whereKey($onlyRow->id)->exists())->toBeTrue();
});

test('the split stays editable after approval for whoever may update the center, the total does not', function () {
    $approved = Proposal::factory()->running()->create();
    $row = centerRowOn($approved);
    $manager = userWithRole('Managers');
    $this->actingAs($manager);

    app(SaveLocationDetails::class)->handle($row, ['targetMen' => 30, 'targetWomen' => '40', 'targetBoys' => 0, 'targetGirls' => null, 'targetBeneficiaries' => 999], $manager);

    $row->refresh();

    expect([$row->target_men, $row->target_women, $row->target_boys, $row->target_girls])->toBe([30, 40, 0, null])
        ->and($row->target_beneficiaries)->toBe(100);

    $errors = centerErrors(fn () => app(SaveLocationDetails::class)->handle($row, ['targetMen' => -1], $manager));

    expect($errors['targetMen'])->toBe([__('centers.crud.split_invalid')])
        ->and($row->fresh()->target_men)->toBe(30);

    $this->actingAs($this->financial);

    expect(fn () => app(SaveLocationDetails::class)->handle($row, ['targetMen' => 5], $this->financial))->toThrow(AuthorizationException::class);
});

test('the Centers section Edit dialog offers and saves the split', function () {
    $approved = Proposal::factory()->running()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $row = centerRowOn($approved, ['target_men' => 10]);
    $manager = userWithRole('Managers');

    $page = fn () => Livewire::actingAs($manager)->withQueryParams(['ptab' => 'projects'])->test('pages::proposals.show', ['proposal' => $approved]);

    $page()
        ->call('openCenterEdit', $row->id)
        ->assertSet('centerSplit.targetMen', '10')
        ->assertSeeHtml('data-test="center-split-girls"')
        ->set('centerSplit.targetMen', '-3')
        ->call('saveCenterEdit')
        ->assertHasErrors(['centerSplit.targetMen']);

    $page()
        ->call('openCenterEdit', $row->id)
        ->set('centerSplit.targetWomen', '25')
        ->set('centerSplit.targetGirls', '5')
        ->call('saveCenterEdit')
        ->assertHasNoErrors();

    $row->refresh();

    expect([$row->target_men, $row->target_women, $row->target_boys, $row->target_girls])->toBe([10, 25, null, 5])
        ->and($row->target_beneficiaries)->toBe(100);
});

test('on an approved proposal SaveCenter writes the split at once and asks only for the rest', function () {
    $approved = Proposal::factory()->running()->create();
    $row = centerRowOn($approved);
    $chief = userWithRole('General Manager');
    $this->actingAs($chief);

    $splitOnly = saveCenter($row, centerData(['proposal_id' => $approved->id, 'target_men' => 40, 'target_women' => 60]), $chief);

    expect($splitOnly->wasRequested())->toBeFalse()
        ->and($splitOnly->center?->id)->toBe($row->id)
        ->and($splitOnly->center?->target_men)->toBe(40)
        ->and($splitOnly->center?->target_women)->toBe(60)
        ->and(ProposalChangeRequest::query()->count())->toBe(0);

    $withTotal = saveCenter($row->fresh(), centerData([
        'proposal_id' => $approved->id,
        'target_beneficiaries' => 130,
        'target_men' => 50,
        'target_women' => 60,
        'reason' => 'The donor raised the figure for this center.',
    ]), $chief);

    $request = ProposalChangeRequest::query()->sole();

    expect($withTotal->changeRequestId)->toBe($request->id)
        ->and($withTotal->center)->toBeNull()
        ->and(array_column($request->changes, 'field'))->toBe(['beneficiaries'])
        ->and($row->fresh()->target_men)->toBe(50)
        ->and($row->fresh()->target_beneficiaries)->toBe(100);
});
