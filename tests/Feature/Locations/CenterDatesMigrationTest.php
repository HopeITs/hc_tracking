<?php

declare(strict_types=1);

use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The project removal's data step (spec 2026-12-09 §6.1): each row's old
 * `status` and dates become the facts that replace them, once, so a center
 * that ran yesterday still runs today. The drop migration's `down()` brings
 * the old columns back for the test, and its `up()` takes them away again.
 */
function centerMigration(string $name): Migration
{
    return require collect(glob(database_path('migrations/2026_12_09_*_'.$name.'.php')))->sole();
}

/**
 * @param  array<string, mixed>  $old
 */
function legacyCenterRow(Proposal $proposal, array $old, int $centers = 0): ProposalLocation
{
    $row = ProposalLocation::factory()->complete()->create(['proposal_id' => $proposal->id]);

    for ($made = 0; $made < $centers; $made++) {
        $row->centers()->create(['center_id' => insertHrCenter((int) $row->city_id)]);
    }

    DB::table('proposal_locations')->where('id', $row->id)->update($old);

    return $row;
}

it('is applied: the row has no lifecycle columns, and dates and the template fact instead', function () {
    expect(Schema::hasColumns('proposal_locations', ['status', 'start_date', 'end_date', 'description', 'slug']))->toBeFalse()
        ->and(Schema::hasColumns('proposal_locations', ['joined_on', 'stopped_on', 'stopped_reason', 'template_confirmed_at']))->toBeTrue()
        ->and(Schema::hasColumns('proposal_location_centers', ['joined_on', 'stopped_on', 'stopped_reason']))->toBeTrue()
        ->and(Schema::hasTable('location_redirects'))->toBeTrue()
        ->and(Schema::hasTable('project_redirects'))->toBeFalse()
        ->and(Schema::hasTable('location_activity_statuses'))->toBeTrue()
        ->and(Schema::hasTable('project_activity_statuses'))->toBeFalse();
});

it('translates each old status into the facts, keeps every slug, and leaves running centers running', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15'));
    $drop = centerMigration('drop_lifecycle_columns_from_proposal_locations');
    $drop->down();
    $made = [];

    try {
        $grant = Proposal::factory()->running()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
        $made[] = $active = legacyCenterRow($grant, ['status' => 'active', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'slug' => 'hc-1-aleppo', 'updated_at' => '2026-02-01 10:00:00']);
        $made[] = $lateJoiner = legacyCenterRow($grant, ['status' => 'active', 'start_date' => '2026-04-01', 'end_date' => '2026-12-31', 'slug' => 'hc-1-homs']);
        $made[] = $closed = legacyCenterRow($grant, ['status' => 'closed', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'slug' => 'hc-1-idlib', 'updated_at' => '2026-05-20 09:00:00']);
        $made[] = $approved = legacyCenterRow($grant, ['status' => 'approved', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'slug' => 'hc-1-hama']);
        $made[] = $draft = legacyCenterRow($grant, ['status' => 'draft', 'slug' => 'hc-1-raqqa']);
        $made[] = $withCenters = legacyCenterRow($grant, ['status' => 'archived', 'start_date' => '2026-03-01', 'end_date' => '2026-12-31', 'slug' => 'hc-1-daraa', 'updated_at' => '2026-04-30 08:00:00'], centers: 2);
        DB::table('activities')->insert([
            'subject_type' => 'proposal_location', 'subject_id' => $closed->id, 'event' => 'project.closed', 'module' => 'projects',
            'changes' => '{}', 'properties' => '{}', 'created_at' => '2026-05-10 12:00:00', 'updated_at' => '2026-05-10 12:00:00',
        ]);

        centerMigration('add_center_dates_to_proposal_locations')->up();
        centerMigration('create_location_redirects_table')->up();
        $drop->up();

        $fresh = fn (ProposalLocation $row): ProposalLocation => ProposalLocation::query()->findOrFail($row->id);

        expect($fresh($active)->state())->toBe(LocationState::Running)
            ->and($fresh($active)->joined_on)->toBeNull()
            ->and($fresh($active)->template_confirmed_at?->toDateTimeString())->toBe('2026-02-01 10:00:00')
            ->and($fresh($lateJoiner)->joined_on?->toDateString())->toBe('2026-04-01')
            ->and($fresh($closed)->stopped_on?->toDateString())->toBe('2026-05-10')
            ->and($fresh($closed)->state())->toBe(LocationState::Stopped)
            ->and($fresh($approved)->state())->toBe(LocationState::WaitingForTemplate)
            ->and($fresh($draft)->state())->toBe(LocationState::WaitingForResponsible)
            ->and($fresh($withCenters)->joined_on)->toBeNull()
            ->and($fresh($withCenters)->stopped_on)->toBeNull()
            ->and($fresh($withCenters)->centers->pluck('stopped_on')->map->toDateString()->all())->toBe(['2026-04-30', '2026-04-30'])
            ->and($fresh($withCenters)->centers->pluck('joined_on')->map->toDateString()->all())->toBe(['2026-03-01', '2026-03-01'])
            ->and($fresh($withCenters)->state())->toBe(LocationState::Stopped)
            ->and(DB::table('location_redirects')->where('slug', 'hc-1-idlib')->value('proposal_location_id'))->toBe($closed->id);
    } finally {
        if (! Schema::hasColumn('proposal_locations', 'stopped_on')) {
            $drop->up();
        }

        DB::table('location_redirects')->whereIn('proposal_location_id', array_map(fn (ProposalLocation $row): int => $row->id, $made))->delete();
        DB::table('proposal_locations')->whereIn('id', array_map(fn (ProposalLocation $row): int => $row->id, $made))->delete();
    }
});

it('rolls back to an old status and dates read from the facts, not a draft everywhere', function () {
    $drop = centerMigration('drop_lifecycle_columns_from_proposal_locations');
    $grant = Proposal::factory()->running()->create([
        'planned_date_begin' => '2026-01-01', 'actual_date_begin' => '2026-02-01',
        'planned_date_end' => '2026-12-31', 'extended_date_end' => '2027-03-31',
    ]);
    $pending = Proposal::factory()->create(['status' => ProposalStatus::Submitted, 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $made = [
        'stopped' => ProposalLocation::factory()->active()->cityWide()->create(['proposal_id' => $grant->id, 'stopped_on' => '2026-05-10']),
        'allCentersStopped' => ProposalLocation::factory()->active()->withCenters(2)->create(['proposal_id' => $grant->id]),
        'oneCenterStopped' => ProposalLocation::factory()->active()->withCenters(2)->create(['proposal_id' => $grant->id]),
        'running' => ProposalLocation::factory()->active()->cityWide()->create(['proposal_id' => $grant->id, 'joined_on' => '2026-04-01']),
        'accepted' => ProposalLocation::factory()->approved()->cityWide()->create(['proposal_id' => $grant->id]),
        'acceptedNotFunded' => ProposalLocation::factory()->approved()->cityWide()->create(['proposal_id' => $pending->id]),
        'unanswered' => ProposalLocation::factory()->complete()->cityWide()->create(['proposal_id' => $grant->id]),
    ];
    [$first, $second] = $made['allCentersStopped']->centerIds();
    $made['allCentersStopped']->centers()->where('center_id', $first)->update(['joined_on' => '2026-03-15', 'stopped_on' => '2026-04-30']);
    $made['allCentersStopped']->centers()->where('center_id', $second)->update(['joined_on' => '2026-03-01', 'stopped_on' => '2026-05-31']);
    $made['oneCenterStopped']->centers()->where('center_id', $made['oneCenterStopped']->centerIds()[0])->update(['stopped_on' => '2026-04-30']);

    $drop->down();

    try {
        $old = DB::table('proposal_locations')
            ->whereIn('id', collect($made)->map->id->all())
            ->get(['id', 'status', 'start_date', 'end_date'])
            ->keyBy('id')
            ->map(fn (object $row): string => "{$row->status} {$row->start_date} {$row->end_date}");

        expect(collect($made)->map(fn (ProposalLocation $row): string => $old[$row->id])->all())->toBe([
            'stopped' => 'closed 2026-02-01 2026-05-10',
            'allCentersStopped' => 'closed 2026-03-01 2026-05-31',
            'oneCenterStopped' => 'active 2026-02-01 2027-03-31',
            'running' => 'active 2026-04-01 2027-03-31',
            'accepted' => 'approved 2026-02-01 2027-03-31',
            'acceptedNotFunded' => 'draft 2026-01-01 2026-12-31',
            'unanswered' => 'draft 2026-02-01 2027-03-31',
        ]);
    } finally {
        $drop->up();

        DB::table('location_redirects')->whereIn('proposal_location_id', collect($made)->map->id->all())->delete();
        DB::table('proposal_locations')->whereIn('id', collect($made)->map->id->all())->delete();
    }
});
