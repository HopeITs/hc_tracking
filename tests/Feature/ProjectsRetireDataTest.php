<?php

declare(strict_types=1);

use App\Enums\MealCoverageScope;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\Media;
use App\Models\Project;
use App\Models\ProposalLocation;
use App\Models\Task;
use App\Support\Locations\ProjectsRetireAudit;
use App\Support\Locations\ProjectsRetireData;
use Illuminate\Support\Facades\DB;

/**
 * Y-18 slice 2 (D-92): the step that takes the audit to zero. It remaps what
 * has a successor (D-94), deletes what the developer ruled out, and refuses to
 * guess for anything else (D-80). Its dry run must print the numbers a real run
 * writes, and a second run must find nothing.
 */
function retire(bool $apply = true): array
{
    return app(ProjectsRetireData::class)->run($apply);
}

/**
 * A project carried by one row of a running proposal.
 *
 * @return array{0: Project, 1: ProposalLocation}
 */
function carriedProject(): array
{
    $project = Activity::withoutRecording(fn (): Project => Project::factory()->create());
    $row = placeRow(['project_id' => $project->id]);

    return [$project, $row];
}

function projectAssignment(int $projectId, int $employeeId, string $status): int
{
    return DB::table('assignments')->insertGetId([
        'assignable_type' => 'project',
        'assignable_id' => $projectId,
        'field' => 'user_id',
        'employee_id' => $employeeId,
        'status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('moves a project task onto the row that carries the project', function () {
    [$project, $row] = carriedProject();
    $task = Activity::withoutRecording(fn () => Task::factory()->create([
        'source_type' => 'project', 'source_id' => $project->id,
    ]));

    $result = retire();

    expect($result['tasks']['moved'])->toBe(1);
    $fresh = DB::table('tasks')->find($task->id);
    expect($fresh->source_type)->toBe('proposal_location')->and((int) $fresh->source_id)->toBe($row->id);
});

it('re-points a stored notification subject at the row', function () {
    [$project, $row] = carriedProject();
    $activity = DB::table('activities')->insertGetId([
        'subject_type' => 'project', 'subject_id' => $project->id, 'module' => 'projects',
        'event' => 'project.activated', 'changes' => '[]', 'properties' => '[]',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    retire();

    $fresh = DB::table('activities')->find($activity);
    expect($fresh->subject_type)->toBe('proposal_location')->and((int) $fresh->subject_id)->toBe($row->id);
});

it('deletes the tasks and history of a project that no longer exists, and lists them', function () {
    $task = Activity::withoutRecording(fn () => Task::factory()->create(['source_type' => 'project', 'source_id' => 9999]));
    $activity = DB::table('activities')->insertGetId([
        'subject_type' => 'project', 'subject_id' => 9999, 'module' => 'projects',
        'event' => 'project.activated', 'changes' => '[]', 'properties' => '[]',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $result = retire();

    expect(DB::table('tasks')->where('id', $task->id)->exists())->toBeFalse()
        ->and(DB::table('activities')->where('id', $activity)->exists())->toBeFalse()
        ->and($result['orphans']['tasks'])->toBe([$task->id])
        ->and($result['orphans']['projects'])->toBe([9999]);
});

it('leaves a task alone when its project exists but no row carries it', function () {
    $project = Activity::withoutRecording(fn (): Project => Project::factory()->create());
    $task = Activity::withoutRecording(fn () => Task::factory()->create(['source_type' => 'project', 'source_id' => $project->id]));

    $result = retire();

    expect(DB::table('tasks')->find($task->id)->source_type)->toBe('project')
        ->and($result['left_alone'])->toContain($task->id)
        ->and(app(ProjectsRetireAudit::class)->isClean(app(ProjectsRetireAudit::class)->run()))->toBeFalse();
});

it('moves a project file to its row and deletes the project copy when a row copy exists', function () {
    [$project, $row] = carriedProject();
    $alone = Media::factory()->create(['mediable_type' => 'project', 'mediable_id' => $project->id, 'path' => 'files/alone.pdf']);
    $copied = Media::factory()->create(['mediable_type' => 'project', 'mediable_id' => $project->id, 'path' => 'files/copied.pdf']);
    $twin = Media::factory()->create(['mediable_type' => 'proposal_location', 'mediable_id' => $row->id, 'path' => 'files/copied.pdf', 'disk' => $copied->disk]);

    $result = retire();

    $fresh = DB::table('media')->find($alone->id);
    expect($fresh->mediable_type)->toBe('proposal_location')->and((int) $fresh->mediable_id)->toBe($row->id)
        ->and(DB::table('media')->where('id', $copied->id)->exists())->toBeFalse()
        ->and(DB::table('media')->where('id', $twin->id)->exists())->toBeTrue()
        ->and($result['media'])->toBe(['moved' => 1, 'deleted' => 1, 'left_alone' => 0]);
});

it('moves a pending owner acknowledgement to the row and deletes the rest', function () {
    [$project, $row] = carriedProject();
    $pending = projectAssignment($project->id, (int) $row->responsible_employee_id, 'pending');
    $stale = projectAssignment($project->id, (int) $row->responsible_employee_id + 1000, 'pending');
    $superseded = projectAssignment($project->id, (int) $row->responsible_employee_id, 'superseded');

    $result = retire();

    $moved = DB::table('assignments')->find($pending);
    expect($moved->assignable_type)->toBe('proposal_location')->and((int) $moved->assignable_id)->toBe($row->id)
        ->and($moved->field)->toBe('responsible_employee_id')
        ->and(DB::table('assignments')->whereIn('id', [$stale, $superseded])->exists())->toBeFalse()
        ->and($result['assignments'])->toBe(['moved' => 1, 'deleted' => 2]);
});

it('deletes the legacy project-scoped coverage row', function () {
    $project = Activity::withoutRecording(fn (): Project => Project::factory()->create());
    $coverage = MealCoverageAssignment::factory()->forProject($project->id)->create();
    DB::table('meal_coverages')->where('id', $coverage->id)->update([
        'scope_type' => MealCoverageScope::Project->value, 'scope_key' => null, 'program_id' => null, 'city_id' => null,
    ]);

    $result = retire();

    expect(DB::table('meal_coverages')->where('id', $coverage->id)->exists())->toBeFalse()
        ->and($result['meal_coverages'])->toBe(1);
});

it('writes nothing on a dry run and reports what a real run writes', function () {
    [$project, $row] = carriedProject();
    $task = Activity::withoutRecording(fn () => Task::factory()->create(['source_type' => 'project', 'source_id' => $project->id]));
    projectAssignment($project->id, (int) $row->responsible_employee_id, 'superseded');

    $dry = retire(false);

    expect(DB::table('tasks')->find($task->id)->source_type)->toBe('project')
        ->and(DB::table('assignments')->where('assignable_type', 'project')->count())->toBe(1);

    $real = retire();

    expect($real)->toEqual($dry);
});

it('finds nothing the second time, and leaves the morph audit at zero', function () {
    [$project] = carriedProject();
    Activity::withoutRecording(fn () => Task::factory()->create(['source_type' => 'project', 'source_id' => $project->id]));
    projectAssignment($project->id, 1, 'superseded');
    retire();

    $again = retire();

    expect($again['tasks']['moved'])->toBe(0)
        ->and($again['assignments'])->toBe(['moved' => 0, 'deleted' => 0])
        ->and(app(ProjectsRetireAudit::class)->run()['morphs'])->each->toBe(0);
});

it('prints the counts from the command and only writes with --apply', function () {
    [$project] = carriedProject();
    projectAssignment($project->id, 1, 'superseded');

    $this->artisan('projects:retire-data')->assertSuccessful();
    expect(DB::table('assignments')->where('assignable_type', 'project')->count())->toBe(1);

    $this->artisan('projects:retire-data', ['--apply' => true])->assertSuccessful();
    expect(DB::table('assignments')->where('assignable_type', 'project')->count())->toBe(0);
});
