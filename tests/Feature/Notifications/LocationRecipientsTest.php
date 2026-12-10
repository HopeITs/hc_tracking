<?php

use App\Enums\NotificationPriority;
use App\Models\Activity;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Notifications\RecipientResolver;
use App\Notifications\ResolvedRecipients;

/*
| A center's own events (`location.*`, module `locations`) since the project
| removal of 2026-12-09: ProjectRecipients merged into LocationOwnedRecipients.
*/

beforeEach(function () {
    $this->managerEmployee = insertHrEmployee(firstNameEn: 'Mona', lastNameEn: 'Manager');
    $this->programManager = userWithRole('Team Member', $this->managerEmployee);
    $this->responsibleEmployee = insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Responsible');
    $this->responsible = userWithRole('Team Member', $this->responsibleEmployee);
    $this->watcher = userWithRole('Managers');
    $this->bystander = userWithRole('Media Team');
    $this->actor = userWithRole('General Manager');
    $this->center = placeRowFrom([
        'user_id' => $this->responsibleEmployee,
        'program_id' => Activity::withoutRecording(fn () => Program::factory()->create(['manager_id' => $this->managerEmployee])->id),
    ], 'active');
});

/**
 * A center activity written by hand, so only the routing is under test.
 *
 * @param  array<string, array{0: mixed, 1: mixed}>  $changes
 * @param  array<string, mixed>  $properties
 */
function centerActivity(ProposalLocation $center, string $event, ?int $actorId, array $changes = [], array $properties = []): Activity
{
    return Activity::withoutRecording(fn () => Activity::query()->create([
        'actor_id' => $actorId,
        'subject_type' => 'proposal_location',
        'subject_id' => $center->id,
        'program_id' => $center->program_id,
        'module' => 'locations',
        'event' => $event,
        'changes' => $changes,
        'properties' => ['label' => $center->headline(), ...$properties],
    ]));
}

function resolvedFor(Activity $activity): ResolvedRecipients
{
    return app(RecipientResolver::class)->resolve($activity);
}

test('a new responsible is told as the person assigned, the one replaced hears it too, and Managers watch', function () {
    $previousEmployee = insertHrEmployee(firstNameEn: 'Pia', lastNameEn: 'Previous');
    $previous = userWithRole('Team Member', $previousEmployee);

    $resolved = resolvedFor(centerActivity($this->center, 'location.owner_changed', $this->actor->id, [
        'responsible_employee_id' => [$previousEmployee, $this->responsibleEmployee],
    ]));

    expect(array_keys($resolved->priorities))->toContain($this->responsible->id, $previous->id, $this->watcher->id, $this->programManager->id)
        ->not->toContain($this->bystander->id, $this->actor->id)
        ->and($resolved->assignedUserIds)->toBe([$this->responsible->id])
        ->and($resolved->priorities[$this->responsible->id])->toBe(NotificationPriority::Important)
        ->and($resolved->priorities[$previous->id])->toBe(NotificationPriority::Info);
});

test('a refusal goes to whoever made the appointment and the program manager, as important', function () {
    $assigner = userWithRole('Managers');

    $resolved = resolvedFor(centerActivity($this->center, 'location.assignment_rejected', $this->responsible->id, properties: [
        'assigned_by' => $assigner->id,
        'employee_ids' => [$this->responsibleEmployee],
    ]));

    expect(array_keys($resolved->priorities))->toContain($assigner->id, $this->programManager->id)
        ->not->toContain($this->responsible->id)
        ->and($resolved->priorities[$assigner->id])->toBe(NotificationPriority::Important);
});

test('an acknowledgement reaches the assigner without making anyone the assigned person', function () {
    $assigner = userWithRole('Managers');

    $resolved = resolvedFor(centerActivity($this->center, 'location.assignment_acknowledged', $this->responsible->id, properties: [
        'assigned_by' => $assigner->id,
    ]));

    expect(array_keys($resolved->priorities))->toContain($assigner->id, $this->programManager->id)
        ->and($resolved->assignedUserIds)->toBe([])
        ->and($resolved->priorities[$assigner->id])->toBe(NotificationPriority::Info);
});

test('a stop reaches the responsible and stays out of anyone who cannot see centers', function () {
    $rolelessEmployee = insertHrEmployee(firstNameEn: 'Nadia', lastNameEn: 'Norole');
    $roleless = Activity::withoutRecording(fn (): User => User::factory()->create(['employee_id' => $rolelessEmployee]));
    $theirs = placeRowFrom(['user_id' => $rolelessEmployee], 'active');

    expect(array_keys(resolvedFor(centerActivity($this->center, 'location.stopped', $this->actor->id))->priorities))
        ->toContain($this->responsible->id, $this->watcher->id)
        ->not->toContain($this->bystander->id)
        ->and(array_keys(resolvedFor(centerActivity($theirs, 'location.stopped', $this->actor->id))->priorities))
        ->toContain($this->watcher->id)
        ->not->toContain($roleless->id);
});
