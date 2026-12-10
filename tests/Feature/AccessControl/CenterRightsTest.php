<?php

use App\Enums\ProposalStatus;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
| Who may change a center of a proposal (decision 4 of the project removal,
| 2026-12-09): proposals.manage-centers (Managers, General Manager) replaced
| projects.update and projects.delete. The center's responsible keeps editing
| their own center, the program's manager edits and stops it, and moving it
| to another responsible stays with proposals.manage-centers.
*/

beforeEach(function () {
    $this->responsibleEmployee = insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Responsible');
    $this->programManagerEmployee = insertHrEmployee(firstNameEn: 'Pavel', lastNameEn: 'Manager');
    $program = Program::factory()->create(['manager_id' => $this->programManagerEmployee]);

    $this->row = ProposalLocation::factory()->create([
        'proposal_id' => Proposal::factory()->running()->create()->id,
        'program_id' => $program->id,
        'responsible_employee_id' => $this->responsibleEmployee,
    ])->fresh();
});

/**
 * The person acting: a role holder with no HR employee, or the row's
 * responsible, the manager of its program, or the manager of another program
 * (each holding only Team Member, so the right comes from answering for the
 * center and not from a permission).
 */
function centerActor(string $who): User
{
    return match ($who) {
        'responsible' => userWithRole('Team Member', test()->responsibleEmployee),
        'program manager' => userWithRole('Team Member', test()->programManagerEmployee),
        'another program\'s manager' => (function (): User {
            $employeeId = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Elsewhere');
            Program::factory()->create(['manager_id' => $employeeId]);

            return userWithRole('Team Member', $employeeId);
        })(),
        default => userWithRole($who),
    };
}

test('each role and each person answering for a center has exactly its rights on it', function (string $who, bool $update, bool $stop, bool $reassign) {
    $actor = Gate::forUser(centerActor($who));

    expect([
        'update' => $actor->allows('update', $this->row),
        'stop' => $actor->allows('stop', $this->row),
        'reassign' => $actor->allows('reassign', $this->row),
    ])->toBe(['update' => $update, 'stop' => $stop, 'reassign' => $reassign]);
})->with([
    'Managers' => ['Managers', true, true, true],
    'General Manager' => ['General Manager', true, true, true],
    'Super Admin' => ['Super Admin', true, true, true],
    'the responsible' => ['responsible', true, false, false],
    'the program manager' => ['program manager', true, true, false],
    'another program\'s manager' => ['another program\'s manager', false, false, false],
    'Team Member' => ['Team Member', false, false, false],
    'Media Team' => ['Media Team', false, false, false],
    'MEAL' => ['MEAL', false, false, false],
    'Financial' => ['Financial', false, false, false],
    'Public Relations' => ['Public Relations', false, false, false],
    'Public Relations Manager' => ['Public Relations Manager', false, false, false],
]);

test('once the responsible rejects the center nobody updates, stops or reassigns it', function (string $who) {
    $rejected = ProposalLocation::factory()->ownerRejected()->create([
        'proposal_id' => $this->row->proposal_id,
        'program_id' => $this->row->program_id,
        'responsible_employee_id' => $this->responsibleEmployee,
    ])->fresh();
    $actor = Gate::forUser(centerActor($who));

    expect($rejected->isOwnerRejected())->toBeTrue()
        ->and($actor->allows('update', $rejected))->toBeFalse()
        ->and($actor->allows('stop', $rejected))->toBeFalse()
        ->and($actor->allows('reassign', $rejected))->toBeFalse();
})->with(['General Manager', 'Managers', 'program manager', 'responsible']);

test('the project lifecycle abilities are gone from a center', function (string $ability) {
    expect(Gate::forUser(userWithRole('Super Admin'))->allows($ability, $this->row))->toBeFalse();
})->with(['activate', 'reopenAsDraft', 'delete', 'restore', 'forceDelete']);

test('a center is seen wherever its proposal is', function () {
    $draftRow = ProposalLocation::factory()->create([
        'proposal_id' => Proposal::factory()->create(['status' => ProposalStatus::ConceptNote])->id,
        'responsible_employee_id' => $this->responsibleEmployee,
    ])->fresh();
    $teamMember = Gate::forUser(userWithRole('Team Member'));
    $financial = Gate::forUser(userWithRole('Financial'));
    $responsible = Gate::forUser(User::factory()->create(['employee_id' => $this->responsibleEmployee]));

    expect($teamMember->allows('view', $this->row))->toBeTrue()
        ->and($teamMember->allows('view', $draftRow))->toBeFalse()
        ->and($financial->allows('view', $draftRow))->toBeTrue()
        ->and($responsible->allows('view', $draftRow))->toBeTrue();
});

test('only the holders of a permission that opens proposals may list centers', function (string $role, bool $allowed) {
    expect(Gate::forUser(userWithRole($role))->allows('viewAny', ProposalLocation::class))->toBe($allowed);
})->with([
    'Team Member' => ['Team Member', true],
    'Financial' => ['Financial', true],
]);

test('an account with no role may not list centers', function () {
    expect(Gate::forUser(User::factory()->create())->allows('viewAny', ProposalLocation::class))->toBeFalse();
});
