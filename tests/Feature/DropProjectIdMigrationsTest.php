<?php

declare(strict_types=1);

use App\Models\ActivityPlan;
use App\Models\ActivityPlanFollowUp;
use App\Models\ProjectActivityStatus;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\Task;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Y-18 slice 2 (D-92): one migration per legacy `project_id` column. Each one
 * refuses to run while a row would lose its place, drops the column (and its
 * foreign key and index) once it is safe, and brings the column back empty on
 * the way down. The suite database is built from the migrations, so the
 * column is already gone: each case puts it back with `down()` first and
 * leaves the database as it found it.
 */
dataset('legacy project_id tables', [
    'schedule_baselines' => ['schedule_baselines', 'drop_project_id_from_schedule_baselines_table'],
    'schedule_dependencies' => ['schedule_dependencies', 'drop_project_id_from_schedule_dependencies_table'],
    'plan_updates' => ['plan_updates', 'drop_project_id_from_plan_updates_table'],
    'activity_plan_follow_up_tasks' => ['activity_plan_follow_up_tasks', 'drop_project_id_from_activity_plan_follow_up_tasks_table'],
    'project_activity_statuses' => ['project_activity_statuses', 'drop_project_id_from_project_activity_statuses_table'],
    'activity_schedules' => ['activity_schedules', 'drop_project_id_from_activity_schedules_table'],
]);

/**
 * The tables whose location column may be empty. `project_activity_statuses`
 * keys on its row (NOT NULL), so a stranded row cannot exist there.
 */
dataset('legacy project_id tables with an optional row', [
    'schedule_baselines' => ['schedule_baselines', 'drop_project_id_from_schedule_baselines_table'],
    'schedule_dependencies' => ['schedule_dependencies', 'drop_project_id_from_schedule_dependencies_table'],
    'plan_updates' => ['plan_updates', 'drop_project_id_from_plan_updates_table'],
    'activity_plan_follow_up_tasks' => ['activity_plan_follow_up_tasks', 'drop_project_id_from_activity_plan_follow_up_tasks_table'],
    'activity_schedules' => ['activity_schedules', 'drop_project_id_from_activity_schedules_table'],
]);

/**
 * One row of $table carrying a legacy project, with or without its location row.
 *
 * @return array<string, mixed>
 */
function legacyRow(string $table, ?int $locationId): array
{
    $legacy = ['project_id' => 999, 'proposal_location_id' => $locationId];

    return match ($table) {
        'schedule_baselines' => $legacy + ['name' => 'Baseline'],
        'schedule_dependencies' => $legacy + [
            'predecessor_type' => 'task', 'predecessor_id' => 1, 'successor_type' => 'task', 'successor_id' => 2,
            'type' => 'fs', 'lag_days' => 0,
        ],
        'plan_updates' => $legacy + ['activity_plan_id' => ActivityPlan::factory()->create()->id, 'month' => '2026-03-01'],
        'activity_plan_follow_up_tasks' => $legacy + [
            'activity_plan_follow_up_id' => ActivityPlanFollowUp::factory()->create()->id,
            'task_id' => Task::factory()->create()->id,
        ],
        'project_activity_statuses' => legacyStatusRow((int) $locationId),
        'activity_schedules' => $legacy + ['result_id' => Result::factory()->create()->id, 'month' => '2026-03-01'],
    };
}

/**
 * A status carries its row (NOT NULL), so it is built from one.
 *
 * @return array<string, mixed>
 */
function legacyStatusRow(int $locationId): array
{
    $status = ProjectActivityStatus::factory()->forLocation(ProposalLocation::query()->findOrFail($locationId))->make();

    return ['project_id' => 999] + collect($status->getAttributes())
        ->only(['proposal_location_id', 'result_id', 'status', 'monthly_report_id'])->all();
}

function dropMigration(string $name): Migration
{
    $file = collect(glob(database_path('migrations/*_'.$name.'.php')))->first();

    expect($file)->not->toBeNull();

    return require $file;
}

function restoreColumn(string $table, Migration $migration): void
{
    if (! Schema::hasColumn($table, 'project_id')) {
        $migration->down();
    }
}

it('is already applied: the column is gone from the suite database', function (string $table) {
    expect(Schema::hasColumn($table, 'project_id'))->toBeFalse();
})->with('legacy project_id tables');

it('brings the column back empty and nullable on the way down', function (string $table, string $name) {
    $migration = dropMigration($name);

    try {
        $migration->down();

        $column = collect(Schema::getColumns($table))->firstWhere('name', 'project_id');
        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeTrue()
            ->and(DB::table($table)->whereNotNull('project_id')->count())->toBe(0)
            ->and(Schema::hasIndex($table, $table.'_project_id_index'))->toBeTrue();
    } finally {
        restoreColumn($table, $migration);
        $migration->up();
    }
})->with('legacy project_id tables');

it('refuses to drop the column while a row points at a project and no location row', function (string $table, string $name) {
    $migration = dropMigration($name);

    try {
        $migration->down();
        DB::table($table)->insert(legacyRow($table, null));

        expect(fn () => $migration->up())->toThrow(RuntimeException::class)
            ->and(Schema::hasColumn($table, 'project_id'))->toBeTrue();
    } finally {
        DB::table($table)->where('project_id', 999)->delete();
        $migration->up();
    }
})->with('legacy project_id tables with an optional row');

it('drops the column once every row has its location row', function (string $table, string $name) {
    $migration = dropMigration($name);
    $place = placeRow();

    try {
        $migration->down();
        DB::table($table)->insert(legacyRow($table, $place->id));

        $migration->up();

        expect(Schema::hasColumn($table, 'project_id'))->toBeFalse()
            ->and(DB::table($table)->where('proposal_location_id', $place->id)->count())->toBe(1);
    } finally {
        DB::table($table)->where('proposal_location_id', $place->id)->delete();
        restoreColumn($table, $migration);
        $migration->up();
    }
})->with('legacy project_id tables');
