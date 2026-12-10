<?php

declare(strict_types=1);

use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Sector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// These replay Y-18's migrations, written before the 2026-12-09 project
// removal: rewind it for each test and apply it again after.
beforeEach(fn () => rewindCenterRemoval());
afterEach(fn () => replayCenterRemoval());

/**
 * Y-18 slice 3 (D-92): `project_sector`, `project_proposal`,
 * `proposal_locations.project_id` and `projects` go, in that order, and
 * `project_redirects` keeps the old links (contracts §7). The suite database
 * is built from the migrations, so everything is already gone: each case puts
 * the legacy schema back with `down()`, plants what it needs and runs the
 * migrations up again, leaving the database as it found it.
 */
function slice3Migration(string $name): Migration
{
    return require collect(glob(database_path('migrations/*_'.$name.'.php')))->sole();
}

/**
 * The legacy schema back, empty: `projects`, both pivots and the row column.
 *
 * @return array{sector: Migration, pivot: Migration, column: Migration, projects: Migration}
 */
function restoreLegacyProjects(): array
{
    $migrations = [
        'sector' => slice3Migration('drop_project_sector_table'),
        'pivot' => slice3Migration('drop_project_proposal_table'),
        'column' => slice3Migration('drop_project_id_from_proposal_locations_table'),
        'projects' => slice3Migration('drop_projects_table'),
    ];

    $migrations['projects']->down();
    $migrations['column']->down();
    $migrations['pivot']->down();
    $migrations['sector']->down();

    return $migrations;
}

/**
 * Clear what a case planted and drop the legacy schema again.
 *
 * @param  array{sector: Migration, pivot: Migration, column: Migration, projects: Migration}  $migrations
 */
function dropLegacyProjects(array $migrations): void
{
    foreach (['project_sector', 'project_proposal'] as $table) {
        if (Schema::hasTable($table)) {
            DB::table($table)->delete();
        }
    }

    if (Schema::hasColumn('proposal_locations', 'project_id')) {
        DB::table('proposal_locations')->update(['project_id' => null]);
    }

    DB::table('project_redirects')->delete();
    DB::table('projects')->delete();

    $migrations['sector']->up();
    $migrations['pivot']->up();
    $migrations['column']->up();
    $migrations['projects']->up();
}

function insertLegacyProject(string $slug): int
{
    $program = Program::factory()->create();

    return DB::table('projects')->insertGetId([
        'slug' => $slug, 'name' => 'Legacy '.$slug, 'status' => 'active',
        'city_id' => insertHrCity(), 'program_id' => $program->id, 'user_id' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function fillRedirects(): void
{
    slice3Migration('create_project_redirects_table')->up();
}

it('is already applied: no projects table, pivot or row column is left', function () {
    expect(Schema::hasTable('projects'))->toBeFalse()
        ->and(Schema::hasTable('project_proposal'))->toBeFalse()
        ->and(Schema::hasTable('project_sector'))->toBeFalse()
        ->and(Schema::hasColumn('proposal_locations', 'project_id'))->toBeFalse()
        ->and(Schema::hasTable('project_redirects'))->toBeTrue();
});

it('redirects each project to the row of its most recent proposal, once', function () {
    $migrations = restoreLegacyProjects();

    try {
        $projectId = insertLegacyProject('aleppo-wells');
        $older = placeRow(['proposal_id' => Proposal::factory()->create(['planned_date_begin' => '2025-01-01'])->id]);
        $latest = placeRow(['proposal_id' => Proposal::factory()->create(['planned_date_begin' => '2026-03-01'])->id]);
        DB::table('proposal_locations')->whereIn('id', [$older->id, $latest->id])->update(['project_id' => $projectId]);
        insertLegacyProject('never-funded');

        fillRedirects();
        fillRedirects();

        expect(DB::table('project_redirects')->where('slug', 'aleppo-wells')->sole()->proposal_location_id)->toBe($latest->id)
            ->and(DB::table('project_redirects')->where('slug', 'never-funded')->exists())->toBeFalse();
    } finally {
        dropLegacyProjects($migrations);
    }
});

it('copies each project sector onto every row that carries the project before dropping the pivot', function () {
    $migrations = restoreLegacyProjects();

    try {
        $projectId = insertLegacyProject('homs-shelter');
        $row = placeRow();
        DB::table('proposal_locations')->where('id', $row->id)->update(['project_id' => $projectId]);
        $sector = Sector::factory()->create();
        DB::table('project_sector')->insert(['project_id' => $projectId, 'sector_id' => $sector->id]);

        $migrations['sector']->up();

        expect(Schema::hasTable('project_sector'))->toBeFalse()
            ->and(DB::table('proposal_location_sector')->where('proposal_location_id', $row->id)->pluck('sector_id')->all())->toBe([$sector->id]);
    } finally {
        DB::table('proposal_location_sector')->delete();
        dropLegacyProjects($migrations);
    }
});

it('refuses to drop project_sector while a project with sectors has no row', function () {
    $migrations = restoreLegacyProjects();

    try {
        $projectId = insertLegacyProject('idlib-school');
        DB::table('project_sector')->insert(['project_id' => $projectId, 'sector_id' => Sector::factory()->create()->id]);

        expect(fn () => $migrations['sector']->up())->toThrow(RuntimeException::class)
            ->and(Schema::hasTable('project_sector'))->toBeTrue();
    } finally {
        dropLegacyProjects($migrations);
    }
});

it('refuses to drop project_proposal while a pair has no row or its beneficiaries are not on the row', function () {
    $migrations = restoreLegacyProjects();

    try {
        $projectId = insertLegacyProject('raqqa-clinic');
        $row = placeRow(['target_beneficiaries' => 40]);
        DB::table('project_proposal')->insert(['project_id' => $projectId, 'proposal_id' => $row->proposal_id, 'target_beneficiaries' => 40]);

        expect(fn () => $migrations['pivot']->up())->toThrow(RuntimeException::class, 'no location row');

        DB::table('proposal_locations')->where('id', $row->id)->update(['project_id' => $projectId, 'target_beneficiaries' => 35]);

        expect(fn () => $migrations['pivot']->up())->toThrow(RuntimeException::class, 'beneficiary')
            ->and(Schema::hasTable('project_proposal'))->toBeTrue();

        DB::table('proposal_locations')->where('id', $row->id)->update(['target_beneficiaries' => 40]);
        $migrations['pivot']->up();

        expect(Schema::hasTable('project_proposal'))->toBeFalse();
    } finally {
        dropLegacyProjects($migrations);
    }
});

it('refuses to drop the row column while a carried project has no redirect', function () {
    $migrations = restoreLegacyProjects();

    try {
        $projectId = insertLegacyProject('deir-farm');
        $row = placeRow();
        DB::table('proposal_locations')->where('id', $row->id)->update(['project_id' => $projectId]);
        $migrations['sector']->up();
        $migrations['pivot']->up();

        expect(fn () => $migrations['column']->up())->toThrow(RuntimeException::class)
            ->and(Schema::hasColumn('proposal_locations', 'project_id'))->toBeTrue();

        fillRedirects();
        $migrations['column']->up();

        expect(Schema::hasColumn('proposal_locations', 'project_id'))->toBeFalse()
            ->and(ProposalLocation::query()->whereKey($row->id)->exists())->toBeTrue();
    } finally {
        dropLegacyProjects($migrations);
    }
});

it('refuses to drop projects while anything still points at it', function () {
    $migrations = restoreLegacyProjects();

    try {
        expect(fn () => $migrations['projects']->up())->toThrow(RuntimeException::class, 'proposal_locations.project_id')
            ->and(Schema::hasTable('projects'))->toBeTrue();
    } finally {
        dropLegacyProjects($migrations);
    }
});
