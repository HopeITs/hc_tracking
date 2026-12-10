<?php

declare(strict_types=1);

use App\Enums\AssignmentStatus;
use App\Enums\ProposalStatus;
use App\Models\Assignment;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Gate;

/**
 * Y-16 slice 2 (D-93): the abilities that gated a project now gate its
 * location row, rule for rule — the owner-rejected block, and
 * `proposals.manage-centers` (was `projects.update`) or answering for the
 * row. Project removal (2026-12-09): a row is seen wherever its proposal is,
 * and activating, reopening, archiving and restoring a row are gone.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->program = Program::factory()->create();
    $this->row = ProposalLocation::factory()->create([
        'program_id' => $this->program->id,
        'responsible_employee_id' => insertHrEmployee(),
    ]);
});

/**
 * A rejected owner assignment on the row.
 */
function rejectRowOwner(ProposalLocation $row): Assignment
{
    return Assignment::factory()->create([
        'assignable_type' => 'proposal_location',
        'assignable_id' => $row->id,
        'field' => 'responsible_employee_id',
        'employee_id' => $row->responsible_employee_id,
        'status' => AssignmentStatus::Rejected,
    ]);
}

test('a row is seen wherever its proposal is: proposals.view-funded holders see the rows of a funded proposal, not of a draft', function () {
    $viewer = userWithRole('Team Member');
    $fundedRow = ProposalLocation::factory()->create(['proposal_id' => Proposal::factory()->running()->create()->id]);
    $draftRow = ProposalLocation::factory()->create([
        'proposal_id' => Proposal::factory()->create(['status' => ProposalStatus::ProposalDraft])->id,
    ]);

    expect($viewer->can('proposals.view'))->toBeFalse()
        ->and($viewer->can('proposals.view-funded'))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('viewAny', ProposalLocation::class))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('view', $fundedRow))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('view', $draftRow))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('view', $fundedRow))->toBeFalse();
});

test('proposals.manage-centers holders may update a row', function () {
    $manager = userWithRole('General Manager');

    expect($manager->can('proposals.manage-centers'))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('update', $this->row))->toBeTrue();
});

test('the responsible employee may update their own row without proposals.manage-centers', function () {
    $owner = User::factory()->create(['employee_id' => $this->row->responsible_employee_id]);

    expect($owner->can('proposals.manage-centers'))->toBeFalse()
        ->and(in_array($this->row->id, $owner->ownedLocationIds(), true))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('update', $this->row))->toBeTrue();
});

test('someone who answers for neither the row nor projects may not update it', function () {
    $stranger = User::factory()->create(['employee_id' => insertHrEmployee()]);

    expect(Gate::forUser($stranger)->allows('update', $this->row))->toBeFalse();
});

test('a rejected owner blocks update and reassign for everyone', function () {
    rejectRowOwner($this->row);
    $this->row->refresh()->load('ownerAssignment');
    $manager = userWithRole('General Manager');

    expect($this->row->isOwnerRejected())->toBeTrue()
        ->and(Gate::forUser($manager)->allows('update', $this->row))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('reassign', $this->row))->toBeFalse();
});

test('reassign stays with proposals.manage-centers, never the row owner', function () {
    $owner = User::factory()->create(['employee_id' => $this->row->responsible_employee_id]);
    $manager = userWithRole('General Manager');

    expect(Gate::forUser($owner)->allows('reassign', $this->row))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('reassign', $this->row))->toBeTrue();
});

test('reopening a closed row as a draft follows proposals.update', function () {
    $pr = userWithRole('Public Relations');
    $teamMember = userWithRole('Team Member');

    expect(Gate::forUser($pr)->allows('reopenAsDraft', $this->row))->toBe($pr->can('proposals.update'))
        ->and(Gate::forUser($teamMember)->allows('reopenAsDraft', $this->row))->toBe($teamMember->can('proposals.update'));
})->skip('Removed with the project page (spec 2026-12-09): a center has no draft or closed state, so reopenAsDraft is gone');

test('activating a row is MEAL confirming its template', function () {
    $meal = mealManager();
    $manager = userWithRole('General Manager');

    expect(Gate::forUser($meal)->allows('activate', $this->row))->toBe($meal->can('report-templates.manage'))
        ->and(Gate::forUser($manager)->allows('activate', $this->row))->toBe($manager->can('report-templates.manage'));
})->skip('Removed with the project page (spec 2026-12-09): a center is no longer activated; the template gate is read from the confirmation (LocationState)');

test('stopping a row follows proposals.manage-centers and the program manager, never the responsible, and a row is never deleted or restored', function () {
    // 2026-12-09: archiving (projects.delete) became stopping a center.
    $manager = userWithRole('General Manager');
    $owner = User::factory()->create(['employee_id' => $this->row->responsible_employee_id]);
    $programManagerEmployee = insertHrEmployee();
    Program::query()->whereKey($this->program->id)->update(['manager_id' => $programManagerEmployee]);
    $programManager = User::factory()->create(['employee_id' => $programManagerEmployee]);

    expect(Gate::forUser($manager)->allows('stop', $this->row))->toBeTrue()
        ->and(Gate::forUser($programManager)->allows('stop', $this->row))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('stop', $this->row))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('delete', $this->row))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('restore', $this->row))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('forceDelete', $this->row))->toBeFalse();
});
