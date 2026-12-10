<?php

declare(strict_types=1);

use App\Models\ActivityPlan;
use App\Models\ActivityPlanFollowUp;
use App\Models\Indicator;
use App\Models\LocationActivityStatus;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\Task;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// These replay Y-18's migrations, written before the 2026-12-09 project
// removal: rewind it for each test and apply it again after.
beforeEach(fn () => rewindCenterRemoval());
afterEach(fn () => replayCenterRemoval());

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
    'indicators' => ['indicators', 'drop_project_id_from_indicators_table'],
    'risks' => ['risks', 'drop_project_id_from_risks_table'],
    'plan_indicators' => ['plan_indicators', 'drop_project_id_from_plan_indicators_table'],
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
    'indicators' => ['indicators', 'drop_project_id_from_indicators_table'],
    'risks' => ['risks', 'drop_project_id_from_risks_table'],
    'plan_indicators' => ['plan_indicators', 'drop_project_id_from_plan_indicators_table'],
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
        'indicators' => $legacy + ['result_id' => Result::factory()->create()->id, 'name' => 'Legacy indicator'],
        'risks' => $legacy + ['name' => 'Legacy risk'],
        'plan_indicators' => $legacy + ['source_type' => 'proposal', 'source_id' => 1, 'indicator_id' => Indicator::factory()->create()->id, 'target' => '10.00'],
    };
}

/**
 * A status carries its row (NOT NULL), so it is built from one.
 *
 * @return array<string, mixed>
 */
function legacyStatusRow(int $locationId): array
{
    $status = LocationActivityStatus::factory()->forLocation(ProposalLocation::query()->findOrFail($locationId))->make();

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

/**
 * The tables that never had a location column: a report belongs to its
 * its template (D-76) and a template names a place (D-75), both NOT NULL, so
 * a stranded row cannot exist and the "refuses" case has nothing to plant.
 */
dataset('template keyed tables', [
    'monthly_reports' => ['monthly_reports', 'drop_project_id_from_monthly_reports_table'],
    'report_templates' => ['report_templates', 'drop_project_id_from_report_templates_table'],
    'meal_coverages' => ['meal_coverages', 'drop_project_id_from_meal_coverages_table'],
]);

it('is already applied on a template-keyed table', function (string $table) {
    expect(Schema::hasColumn($table, 'project_id'))->toBeFalse();
})->with('template keyed tables');

it('brings a template-keyed column back empty and nullable on the way down', function (string $table, string $name) {
    $migration = dropMigration($name);

    try {
        $migration->down();

        $column = collect(Schema::getColumns($table))->firstWhere('name', 'project_id');
        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeTrue()
            ->and(Schema::hasIndex($table, $table.'_project_id_index'))->toBeTrue();
    } finally {
        restoreColumn($table, $migration);
        $migration->up();
    }
})->with('template keyed tables');

it('drops a template-keyed column that still holds a legacy value, keeping the row', function (string $table, string $name) {
    $migration = dropMigration($name);
    $report = MonthlyReport::factory()->create();
    $id = match ($table) {
        'monthly_reports' => $report->id,
        'report_templates' => $report->report_template_id,
        'meal_coverages' => MealCoverageAssignment::factory()->forPlace(placeRow()->place())->create()->id,
    };

    try {
        $migration->down();
        DB::table($table)->where('id', $id)->update(['project_id' => 999]);

        $migration->up();

        expect(Schema::hasColumn($table, 'project_id'))->toBeFalse()
            ->and(DB::table($table)->where('id', $id)->exists())->toBeTrue();
    } finally {
        restoreColumn($table, $migration);
        $migration->up();
    }
})->with('template keyed tables');

/**
 * The place a target is unique at (contracts.md §12.1): the generated
 * `place_key` and its unique replace the project-keyed one.
 */
it('keeps one target per source, indicator and place', function () {
    $row = placeRow();
    $indicator = Indicator::factory()->create();
    $attributes = ['source_type' => 'proposal', 'source_id' => $row->proposal_id, 'indicator_id' => $indicator->id, 'proposal_location_id' => $row->id, 'target' => '10.00'];

    DB::table('plan_indicators')->insert($attributes);

    expect(DB::table('plan_indicators')->where('indicator_id', $indicator->id)->value('place_key'))->toBe((string) $row->id)
        ->and(Schema::hasIndex('plan_indicators', 'plan_indicators_source_indicator_place_unique'))->toBeTrue()
        ->and(fn () => DB::table('plan_indicators')->insert($attributes))->toThrow(QueryException::class);
});

it('keys an annual-plan target on its place and an unplaced one on 0', function () {
    $indicator = Indicator::factory()->create();
    $programId = Program::factory()->create()->id;
    DB::table('plan_indicators')->insert([
        ['source_type' => 'annual_plan', 'source_id' => 1, 'indicator_id' => $indicator->id, 'city_id' => 7, 'program_id' => $programId, 'center_id' => 12, 'city_wide' => false, 'target' => '5.00'],
        ['source_type' => 'annual_plan', 'source_id' => 2, 'indicator_id' => $indicator->id, 'city_id' => null, 'program_id' => null, 'center_id' => null, 'city_wide' => false, 'target' => '5.00'],
    ]);

    expect(DB::table('plan_indicators')->where('indicator_id', $indicator->id)->orderBy('source_id')->pluck('place_key')->all())->toBe(['7-'.$programId.'-12-0', '0']);
});

it('refuses to add the place key while two targets would share a place, and writes nothing', function () {
    $migration = dropMigration('add_place_key_to_plan_indicators_table');
    // Two annual-plan targets of one plan and indicator at one centre: the
    // project-keyed unique allowed them (their project was NULL), D-44 does not.
    $indicator = Indicator::factory()->create();
    $attributes = ['source_type' => 'annual_plan', 'source_id' => 1, 'indicator_id' => $indicator->id, 'city_id' => 7, 'program_id' => Program::factory()->create()->id, 'center_id' => 12, 'target' => '10.00'];

    try {
        $migration->down();
        DB::table('plan_indicators')->insert([$attributes, $attributes]);

        expect(fn () => $migration->up())->toThrow(RuntimeException::class)
            ->and(Schema::hasColumn('plan_indicators', 'place_key'))->toBeFalse();
    } finally {
        DB::table('plan_indicators')->where('indicator_id', $indicator->id)->delete();
        $migration->up();
    }
});
