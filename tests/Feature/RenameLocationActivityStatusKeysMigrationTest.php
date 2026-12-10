<?php

declare(strict_types=1);

use App\Models\LocationActivityStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Project removal clean-up (2026-12-10): the unique index and the three
| foreign keys of `location_activity_statuses` carry the table's own name.
| The migration runs both ways and twice, and the keys still guard the rows.
*/

function renameLocationActivityStatusKeys(): Migration
{
    return require collect(glob(database_path('migrations/*_rename_location_activity_status_keys.php')))->sole();
}

/**
 * @return array{indexes: list<string>, foreign: list<string>}
 */
function locationActivityStatusKeyNames(): array
{
    return [
        'indexes' => collect(Schema::getIndexes('location_activity_statuses'))->pluck('name')->reject(fn (string $name): bool => $name === 'primary')->sort()->values()->all(),
        'foreign' => collect(Schema::getForeignKeys('location_activity_statuses'))->pluck('name')->sort()->values()->all(),
    ];
}

afterEach(fn () => renameLocationActivityStatusKeys()->up());

test('the keys carry the table name, and down and up swap them both ways, twice without harm', function () {
    $new = [
        'indexes' => ['location_activity_statuses_location_result_unique', 'location_activity_statuses_report_foreign', 'location_activity_statuses_result_foreign'],
        'foreign' => ['location_activity_statuses_location_foreign', 'location_activity_statuses_report_foreign', 'location_activity_statuses_result_foreign'],
    ];

    expect(locationActivityStatusKeyNames())->toBe($new);

    renameLocationActivityStatusKeys()->down();
    renameLocationActivityStatusKeys()->down();

    expect(locationActivityStatusKeyNames())->toBe([
        'indexes' => ['project_activity_statuses_location_result_unique', 'project_activity_statuses_report_foreign', 'project_activity_statuses_result_foreign'],
        'foreign' => ['project_activity_statuses_location_foreign', 'project_activity_statuses_report_foreign', 'project_activity_statuses_result_foreign'],
    ]);

    renameLocationActivityStatusKeys()->up();
    renameLocationActivityStatusKeys()->up();

    expect(locationActivityStatusKeyNames())->toBe($new);
});

test('the renamed keys still keep one status per row and activity, and still cascade and restrict', function () {
    renameLocationActivityStatusKeys()->down();
    renameLocationActivityStatusKeys()->up();

    $status = LocationActivityStatus::factory()->create();

    expect(fn () => DB::table('location_activity_statuses')->insert([
        'proposal_location_id' => $status->proposal_location_id, 'result_id' => $status->result_id, 'status' => 'started',
        'monthly_report_id' => $status->monthly_report_id, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::table('monthly_reports')->where('id', $status->monthly_report_id)->delete())->toThrow(QueryException::class);

    DB::table('results')->where('id', $status->result_id)->delete();

    expect(DB::table('location_activity_statuses')->where('id', $status->id)->exists())->toBeFalse();
});
