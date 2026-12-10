<?php

declare(strict_types=1);

use App\Models\Media;
use App\Models\ProposalLocation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// These replay a migration written before the 2026-12-09 project removal:
// rewind it for each test and apply it again after.
beforeEach(fn () => rewindCenterRemoval());
afterEach(fn () => replayCenterRemoval());

/**
 * Y-18 follow-up: rows still typed `project` after `projects` was dropped
 * move to the row `project_redirects` names, or go when there is none. The
 * suite database already ran the migration, so each test plants the leftover
 * rows and runs `up()` again.
 */
function runRetireLeftoverProjectMorphRows(): void
{
    (require database_path('migrations/2026_12_07_135710_retire_leftover_project_morph_rows.php'))->up();
}

function redirectProject(int $projectId, ProposalLocation $row): void
{
    DB::table('project_redirects')->insert([
        'slug' => "old-project-{$projectId}",
        'project_id' => $projectId,
        'proposal_location_id' => $row->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function insertProjectActivity(int $projectId): int
{
    return DB::table('activities')->insertGetId([
        'subject_type' => 'project',
        'subject_id' => $projectId,
        'module' => 'projects',
        'event' => 'project.updated',
        'changes' => '[]',
        'properties' => '{}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function insertProjectNotification(int $projectId, User $user): string
{
    $id = (string) Str::uuid();

    DB::table('notifications')->insert([
        'id' => $id,
        'type' => 'activity',
        'notifiable_type' => 'user',
        'notifiable_id' => $user->id,
        'data' => '{}',
        'module' => 'projects',
        'subject_type' => 'project',
        'subject_id' => $projectId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

test('a leftover project row with a redirect moves to the redirected place', function () {
    $row = ProposalLocation::factory()->create();
    $user = User::factory()->create();
    redirectProject(7, $row);
    $task = Task::factory()->create(['source_type' => 'project', 'source_id' => 7]);
    $subtask = Task::factory()->create(['source_type' => 'project', 'source_id' => 7, 'parent_task_id' => $task->id]);
    $activityId = insertProjectActivity(7);
    $notificationId = insertProjectNotification(7, $user);
    $file = Media::factory()->create(['mediable_type' => 'project', 'mediable_id' => 7]);

    runRetireLeftoverProjectMorphRows();

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'source_type' => 'proposal_location', 'source_id' => $row->id]);
    $this->assertDatabaseHas('tasks', ['id' => $subtask->id, 'source_type' => 'proposal_location', 'source_id' => $row->id, 'parent_task_id' => $task->id]);
    $this->assertDatabaseHas('activities', ['id' => $activityId, 'subject_type' => 'proposal_location', 'subject_id' => $row->id]);
    $this->assertDatabaseHas('notifications', ['id' => $notificationId, 'subject_type' => 'proposal_location', 'subject_id' => $row->id]);
    $this->assertDatabaseHas('media', ['id' => $file->id, 'mediable_type' => 'proposal_location', 'mediable_id' => $row->id]);
});

test('a leftover project row with no redirect is deleted, and a subtask that stays loses its parent', function () {
    $user = User::factory()->create();
    $stranded = Task::factory()->create(['source_type' => 'project', 'source_id' => 8]);
    $kept = Task::factory()->create(['parent_task_id' => $stranded->id]);
    $activityId = insertProjectActivity(8);
    $notificationId = insertProjectNotification(8, $user);
    $file = Media::factory()->create(['mediable_type' => 'project', 'mediable_id' => 8]);

    runRetireLeftoverProjectMorphRows();

    $this->assertModelMissing($stranded);
    $this->assertDatabaseHas('tasks', ['id' => $kept->id, 'source_type' => 'proposal', 'parent_task_id' => null]);
    $this->assertDatabaseMissing('activities', ['id' => $activityId]);
    $this->assertDatabaseMissing('notifications', ['id' => $notificationId]);
    $this->assertModelMissing($file);
});

test('alert-ledger entries and acknowledgements of a project go even when it has a redirect', function () {
    $row = ProposalLocation::factory()->create();
    $user = User::factory()->create();
    redirectProject(7, $row);
    DB::table('notification_alert_ledger')->insert([
        'rule' => 'project_overdue',
        'subject_type' => 'project',
        'subject_id' => 7,
        'stage' => 'first',
        'user_id' => $user->id,
        'fired_at' => now(),
    ]);
    DB::table('assignments')->insert([
        'assignable_type' => 'project',
        'assignable_id' => 7,
        'field' => 'responsible_employee_id',
        'employee_id' => 501,
    ]);

    runRetireLeftoverProjectMorphRows();

    $this->assertDatabaseMissing('notification_alert_ledger', ['subject_type' => 'project']);
    $this->assertDatabaseMissing('assignments', ['assignable_type' => 'project']);
});
