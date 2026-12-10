<?php

use App\Enums\AssignmentStatus;
use App\Enums\LocationState;
use App\Enums\NotificationPriority;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Assignment;
use App\Models\HrContract;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\QuickActions;
use Livewire\Livewire;

/**
 * A draft **place** in a program run by a manager, put in the charge of
 * $ownerEmployee by an assigner.
 *
 * Y-17: the appointment belongs to the location row — `ProposalLocation`
 * raises it from `responsible_employee_id`, and nothing is asked of a
 * project any more (`Project::assignmentFields()` is empty). `project` is
 * the row, so every case below reads the place.
 *
 * @return array{project: ProposalLocation, owner: User, assigner: User, programManager: User}
 */
function projectAssignedToANewOwner(): array
{
    $managerEmployee = insertHrEmployee(firstNameEn: 'Mona', lastNameEn: 'Manager');
    $programManager = userWithRole('MEAL', $managerEmployee);
    $ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $owner = userWithRole('Managers', $ownerEmployee);
    $assigner = userWithRole('General Manager', insertHrEmployee(firstNameEn: 'Gina', lastNameEn: 'General'));

    $row = placeRowFrom([
        'name' => 'Winter Support',
        'program_id' => Activity::withoutRecording(fn () => Program::factory()->create(['manager_id' => $managerEmployee])->id),
        'user_id' => insertHrEmployee(),
    ], 'draft');

    test()->actingAs($assigner);
    $row->update(['responsible_employee_id' => $ownerEmployee]);

    return ['project' => $row->fresh(), 'owner' => $owner, 'assigner' => $assigner, 'programManager' => $programManager];
}

test('putting someone in charge asks them to acknowledge or reject, as important', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner] = projectAssignedToANewOwner();

    $assignment = $project->currentAssignment('responsible_employee_id');
    $notification = UserNotification::query()->forUser($owner)->sole();

    expect($assignment->status)->toBe(AssignmentStatus::Pending)
        ->and($assignment->employee_id)->toBe($owner->employee_id)
        ->and($assignment->assigned_by)->toBe($assigner->id)
        ->and($assignment->seen_at)->toBeNull()
        ->and($notification->priority)->toBe(NotificationPriority::Important)
        ->and(array_column($notification->data['actions'], 'type'))->toBe(['assignment.acknowledge', 'assignment.reject']);
});

test('putting yourself in charge needs nobody to agree', function () {
    $employee = insertHrEmployee();
    $self = userWithRole('General Manager', $employee);
    $this->actingAs($self);

    $project = ProposalLocation::factory()->complete()->create(['responsible_employee_id' => $employee]);

    expect($project->currentAssignment('responsible_employee_id')->status)->toBe(AssignmentStatus::Acknowledged)
        ->and($project->isAssignmentAcknowledged('responsible_employee_id'))->toBeTrue();
});

test('reassigning keeps every row and only the latest one stands', function () {
    ['project' => $project] = projectAssignedToANewOwner();
    $nextEmployee = insertHrEmployee();

    $project->update(['responsible_employee_id' => $nextEmployee]);

    $rows = $project->assignments()->orderBy('id')->get();

    expect($rows->pluck('status')->all())->toBe([AssignmentStatus::Superseded, AssignmentStatus::Pending])
        ->and($project->currentAssignment('responsible_employee_id')->employee_id)->toBe($nextEmployee);
});

test('bulk loads inside withoutRecording ask nobody', function () {
    placeRow();

    expect(Assignment::query()->count())->toBe(0);
});

test('acknowledging with a note tells the assigner and the program manager', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner, 'programManager' => $programManager] = projectAssignedToANewOwner();

    $this->actingAs($owner);
    $project->currentAssignment('responsible_employee_id')->acknowledge($owner, 'Accepted, but I am on leave until the 15th');

    $assignment = $project->currentAssignment('responsible_employee_id');

    expect($assignment->status)->toBe(AssignmentStatus::Acknowledged)
        ->and($assignment->response_note)->toBe('Accepted, but I am on leave until the 15th')
        ->and($assignment->responded_by)->toBe($owner->id)
        ->and($project->fresh()->isAssignmentAcknowledged('responsible_employee_id'))->toBeTrue()
        ->and(sentencesFor($assigner))->toContain($owner->name.' acknowledged being the owner of “'.$project->label().'”')
        ->and(sentencesFor($programManager))->toContain($owner->name.' acknowledged being the owner of “'.$project->label().'”');
});

test('marking the assignment seen keeps the first time and leaves it pending', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();

    // 2026-12-09: the place page that marked it is gone; the rule is the
    // assignment's own.
    $this->actingAs($owner);
    $project->currentAssignment('responsible_employee_id')->markSeen();
    $seenAt = $project->currentAssignment('responsible_employee_id')->seen_at;

    $this->travel(5)->minutes();
    $project->currentAssignment('responsible_employee_id')->markSeen();

    expect($seenAt)->not->toBeNull()
        ->and($project->currentAssignment('responsible_employee_id')->seen_at->equalTo($seenAt))->toBeTrue()
        ->and($project->currentAssignment('responsible_employee_id')->status)->toBe(AssignmentStatus::Pending);
});

test('rejecting needs a reason', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();

    // 2026-12-09: the responsible declines from the proposal page.
    keepPlaceOpen($project);

    Livewire::actingAs($owner)
        ->test('pages::proposals.show', ['proposal' => $project->proposal])
        ->call('openPlaceDecline', $project->id)
        ->set('placeDeclineNote', 'no')
        ->call('declinePlaceAssignment')
        ->assertHasErrors('placeDeclineNote');

    expect($project->currentAssignment('responsible_employee_id')->status)->toBe(AssignmentStatus::Pending);
});

test('a rejection reaches the assigner and the program manager with the reason', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner, 'programManager' => $programManager] = projectAssignedToANewOwner();

    $this->actingAs($owner);
    $project->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');

    $sentence = $owner->name.' rejected being the owner of “'.$project->label().'”: Already running three projects';

    expect($project->currentAssignment('responsible_employee_id')->status)->toBe(AssignmentStatus::Rejected)
        ->and(sentencesFor($assigner))->toContain($sentence)
        ->and(sentencesFor($programManager))->toContain($sentence)
        ->and(UserNotification::query()->forUser($programManager)->get()->contains(fn (UserNotification $row): bool => $row->priority === NotificationPriority::Important))->toBeTrue()
        ->and(sentencesFor($owner))->not->toContain($sentence);
});

test('only the assignee can respond, and only while it is pending', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner] = projectAssignedToANewOwner();
    $assignment = $project->currentAssignment('responsible_employee_id');

    expect($assigner->can('respond', $assignment))->toBeFalse()
        ->and($owner->can('respond', $assignment))->toBeTrue();

    $assignment->acknowledge($owner);

    expect($owner->can('respond', $assignment->fresh()))->toBeFalse();
});

test('the quick actions acknowledge in one click and send rejection to the reason form', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();
    $notification = UserNotification::query()->forUser($owner)->sole();

    $reject = app(QuickActions::class)->run($owner, $notification, 'assignment.reject');
    $acknowledge = app(QuickActions::class)->run($owner, $notification, 'assignment.acknowledge');
    $again = app(QuickActions::class)->run($owner, $notification, 'assignment.acknowledge');

    // 2026-12-09: the reason form is the decline dialog of the center's card.
    expect($reject['redirect'])->toBe(route('proposals.show', $project->proposal).'?respond=reject&center='.$project->id.'#center-'.$project->id)
        ->and($acknowledge['ok'])->toBeTrue()
        ->and($project->currentAssignment('responsible_employee_id')->status)->toBe(AssignmentStatus::Acknowledged)
        ->and($again['ok'])->toBeFalse()
        ->and($again['message'])->toBe('notifications.quick.already_done');
});

test('a rejection locks the project for everyone: no edit, no new owner', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner, 'programManager' => $programManager] = projectAssignedToANewOwner();
    $superAdmin = userWithRole('Super Admin');

    expect($assigner->can('update', $project))->toBeTrue();

    $project->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');
    $locked = $project->fresh();

    expect($assigner->can('update', $locked))->toBeFalse()
        ->and($assigner->can('reassign', $locked))->toBeFalse()
        ->and($superAdmin->can('update', $locked))->toBeFalse()
        ->and($superAdmin->can('reassign', $locked))->toBeFalse()
        ->and($programManager->can('reassign', $locked))->toBeFalse()
        ->and($owner->can('update', $locked))->toBeFalse();
});

test('the rejected project tells the assigner that nothing can be done any more', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner] = projectAssignedToANewOwner();
    $project->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');

    Livewire::actingAs($assigner)
        ->test('pages::projects.show', ['project' => $project->slug])
        ->assertSeeHtml('data-status="rejected"')
        ->assertSee('Already running three projects')
        ->assertSee(__('projects.assignment_rejected_hint'))
        ->assertDontSeeHtml('data-test="assignment-reconfirm-button"');
})->skip('Removed with the project page (spec 2026-12-09): the center page\'s assignment panel and its rejected hint are gone; the lock itself is covered by the rejection-locks case');

test('the projects page badges a rejected owner and nothing else', function () {
    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner] = projectAssignedToANewOwner();

    Livewire::actingAs($assigner)->test('pages::projects.index')->assertDontSeeHtml('data-test="owner-rejected-badge"');

    $project->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');

    Livewire::actingAs($assigner)->test('pages::projects.index')->assertSeeHtml('data-test="owner-rejected-badge"')->assertSee('Rejected');
})->skip('Removed with the project page (spec 2026-12-09): the Projects directory and its rejected-owner badge are gone');

test('only the CEO can unblock a rejected place, and unblocking asks the same person again with a note', function () {
    $department = insertHrDepartment();
    $topEmployee = insertHrEmployee(firstNameEn: 'Fredy', lastNameEn: 'Top');
    $top = userWithRole('General Manager', $topEmployee);
    insertHrContract($topEmployee, insertHrPosition($department, 'Chief Executive Officer'));

    ['project' => $project, 'owner' => $owner, 'assigner' => $assigner] = projectAssignedToANewOwner();
    $project->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');

    // 2026-12-09: the directory's Blocked badge and unblock dialog are gone;
    // the rule is the assignment's and its policy's.
    $rejected = $project->fresh()->ownerAssignment;
    expect($assigner->can('unblock', $rejected))->toBeFalse()
        ->and($top->can('unblock', $rejected))->toBeTrue();

    $this->actingAs($top);
    $rejected->unblock($top, 'Talked to Omar, he will take it');

    $current = $project->fresh()->currentAssignment('responsible_employee_id');

    expect($rejected->fresh()->status)->toBe(AssignmentStatus::Superseded)
        ->and($current->status)->toBe(AssignmentStatus::Pending)
        ->and($current->employee_id)->toBe($owner->employee_id)
        ->and($assigner->can('update', $project->fresh()))->toBeTrue()
        ->and(Activity::query()->where('event', 'like', '%.assignment_unblocked')->sole()->properties['note'])->toBe('Talked to Omar, he will take it');
});

test('the top level is the holder of the configured position title, and hears only a program manager rejecting', function () {
    $department = insertHrDepartment();
    $topEmployee = insertHrEmployee(firstNameEn: 'Fredy', lastNameEn: 'Top');
    $top = userWithRole('MEAL', $topEmployee);
    $chief = insertHrPosition($department, 'Chief Executive Officer');
    insertHrContract($topEmployee, $chief);
    insertHrPosition($department, 'Head of Finance', directManagerId: $chief);
    insertHrPosition($department, 'Head of IT', directManagerId: $chief);

    // The deputy has no direct manager either, but not the configured title.
    $deputyEmployee = insertHrEmployee(firstNameEn: 'Dina', lastNameEn: 'Deputy');
    $deputy = userWithRole('MEAL', $deputyEmployee);
    $deputyPosition = insertHrPosition($department, 'Deputy Chief Executive Officer');
    insertHrContract($deputyEmployee, $deputyPosition);
    insertHrPosition($department, 'Assistant', directManagerId: $deputyPosition);

    expect(HrContract::topLevelEmployeeIds())->toBe([$topEmployee]);

    // An ordinary owner rejects: the top level is not told.
    ['project' => $first, 'owner' => $owner] = projectAssignedToANewOwner();
    $this->actingAs($owner);
    $first->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');

    expect(sentencesFor($top))->toBe([]);

    // A program manager (answers to the top level) acknowledges: still not told.
    $managerEmployee = insertHrEmployee(firstNameEn: 'Pam', lastNameEn: 'Programs');
    insertHrContract($managerEmployee, insertHrPosition($department, 'Program Manager', directManagerId: $chief));
    $programManager = userWithRole('MEAL', $managerEmployee);
    Activity::withoutRecording(fn () => Program::factory()->create(['manager_id' => $managerEmployee]));
    $assigner = userWithRole('General Manager');
    $second = Activity::withoutRecording(fn () => placeRowFrom(['name' => 'Spring Support']));
    $this->actingAs($assigner);
    $second->update(['responsible_employee_id' => $managerEmployee]);
    $this->actingAs($programManager);
    $second->currentAssignment('responsible_employee_id')->acknowledge($programManager);

    expect(sentencesFor($top))->toBe([]);

    // A program manager rejects: now the top level is told.
    $third = Activity::withoutRecording(fn () => placeRowFrom(['name' => 'Summer Support']));
    $this->actingAs($assigner);
    $third->update(['responsible_employee_id' => $managerEmployee]);
    $this->actingAs($programManager);
    $third->currentAssignment('responsible_employee_id')->reject($programManager, 'Already running three projects');

    // A row is named by its place (Y-16), not by the project's name.
    expect(sentencesFor($top)[0])->toStartWith($programManager->name.' rejected being the owner of “'.$third->fresh()->label().'”');
    expect(sentencesFor($deputy))->toBe([]);
});

/*
| Y-17: three cases went with the create form, which the [contract] removes
| in §8 — a new project's starting status whatever the form sends, the owner
| dropdown listing only program managers, and a programme picking its
| manager. A place is placed and owned on the proposal now. They are named
| in the Y-17 handoff.
*/

test('editing a project through the form leaves its status alone', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();
    $project->currentAssignment('responsible_employee_id')->acknowledge($owner);
    $project->update(['status' => 'active', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.index')
        ->call('openEditModal', $project->id)
        ->set('description', 'Revised through the form')
        ->call('saveProject')
        ->assertHasNoErrors();

    expect($project->fresh())
        ->description->toBe('Revised through the form')
        ->status->toBe('active');
})->skip('Removed with the project page (spec 2026-12-09): a center has no status and the directory\'s place form is gone');

test('answering reads the notification and takes its buttons away', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();
    $before = UserNotification::query()->forUser($owner)->sole();

    expect($before->read_at)->toBeNull()
        ->and(array_column($before->data['actions'], 'type'))->toBe(['assignment.acknowledge', 'assignment.reject']);

    $this->actingAs($owner);
    $project->currentAssignment('responsible_employee_id')->reject($owner, 'Already running three projects');

    $after = UserNotification::query()->forUser($owner)->sole();

    expect($after->read_at)->not->toBeNull()
        ->and($after->data['actions'])->toBe([]);
});

test('marking the assignment seen reads its notification but keeps its buttons', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();

    $this->actingAs($owner);
    $project->currentAssignment('responsible_employee_id')->markSeen();

    $row = UserNotification::query()->forUser($owner)->sole();

    expect($row->read_at)->not->toBeNull()
        ->and(array_column($row->data['actions'], 'type'))->toBe(['assignment.acknowledge', 'assignment.reject']);
});

test('answering from the bell updates an open proposal page', function () {
    // 2026-12-09: the responsible is asked on the proposal page now.
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();
    keepPlaceOpen($project);
    $notification = UserNotification::query()->forUser($owner)->sole();

    $page = Livewire::actingAs($owner)
        ->test('pages::proposals.show', ['proposal' => $project->proposal])
        ->assertSeeHtml('data-test="accept-place-'.$project->id.'"');

    app(QuickActions::class)->run($owner, $notification, 'assignment.acknowledge');

    $page->dispatch('notification-received')->assertDontSeeHtml('data-test="accept-place-'.$project->id.'"');
});

test('reassigning takes the old owner\'s buttons away', function () {
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();

    $project->update(['responsible_employee_id' => insertHrEmployee()]);

    expect(UserNotification::query()->forUser($owner)->sole()->data['actions'])->toBe([]);
});

test('accepting on the proposal page moves a center of a donor-approved proposal on to its template, and declining blocks it', function () {
    // 2026-12-09: a center has no status; accepting passes the responsible
    // gate (LocationState), declining blocks the center.
    ['project' => $project, 'owner' => $owner] = projectAssignedToANewOwner();
    keepPlaceOpen($project);

    expect($project->fresh()->state())->toBe(LocationState::WaitingForResponsible);

    Livewire::actingAs($owner)
        ->test('pages::proposals.show', ['proposal' => $project->proposal])
        ->call('openPlaceDecline', $project->id)
        ->set('placeDeclineNote', 'I cannot take this center on.')
        ->call('declinePlaceAssignment')
        ->assertHasNoErrors();

    expect($project->fresh()->isOwnerRejected())->toBeTrue();

    // The top level lifting the block is covered by ProposalApprovalTest; here the same person is asked again.
    $project->currentAssignment('responsible_employee_id')->forceFill(['status' => AssignmentStatus::Pending])->save();

    Livewire::actingAs($owner)
        ->test('pages::proposals.show', ['proposal' => $project->proposal])
        ->call('acceptPlaceAssignment', $project->id);

    expect($project->fresh()->isAssignmentAcknowledged('responsible_employee_id'))->toBeTrue()
        ->and($project->fresh()->state())->toBe(LocationState::WaitingForTemplate);
});

/**
 * Keep the place's proposal approved by its donor and running around today,
 * so the place is still open and its responsible is asked about it.
 */
function keepPlaceOpen(ProposalLocation $place): void
{
    $place->proposal->forceFill([
        'status' => ProposalStatus::Approved,
        'planned_date_begin' => now()->subMonth()->toDateString(),
        'actual_date_begin' => now()->subMonth()->toDateString(),
        'planned_date_end' => now()->addYear()->toDateString(),
        'actual_date_end' => null,
        'extended_date_end' => null,
    ])->saveQuietly();
}
