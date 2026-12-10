<?php

use App\Enums\MealCoverageScope;
use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\LibraryIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Database\Seeders\RecordProgramShowcaseSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * Two programs: one delivering at one row of an approved proposal, one with
 * no delivery yet. Three governorates, institutional library indicators for
 * every level, and two staff accounts to assign.
 *
 * @return array{busy: Program, idle: Program}
 */
function recordProgramShowcaseFixture(): array
{
    userWithRole('Super Admin', insertHrEmployee());

    return Activity::withoutRecording(function (): array {
        foreach (['Rana', 'Omar'] as $name) {
            User::factory()->create(['employee_id' => insertHrEmployee(firstNameEn: $name)]);
        }

        $cities = [insertHrCity('Aleppo'), insertHrCity('Homs', 'حمص'), insertHrCity('Hama', 'حماة')];

        foreach (['impact', 'outcome', 'output', 'output'] as $level) {
            LibraryIndicator::factory()->create(['suggested_level' => $level]);
        }

        Donor::factory()->create(['is_internal' => false]);
        $busy = Program::factory()->create(['name_en' => 'Study Zone']);
        $idle = Program::factory()->create(['name_en' => 'CYG']);
        // A running grant and one that ended last year, both approved without grant dates.
        foreach ([[$cities[0], '2026-01-01', '2026-12-31'], [$cities[1], '2025-01-01', '2025-12-31']] as [$cityId, $begin, $end]) {
            $proposal = Proposal::factory()->create(['planned_date_begin' => $begin, 'planned_date_end' => $end]);
            $proposal->forceFill(['status' => ProposalStatus::Approved])->save();
            $responsible = insertHrEmployee(firstNameEn: 'Lina');
            User::factory()->create(['employee_id' => $responsible]);
            ProposalLocation::factory()->create(['proposal_id' => $proposal->id, 'city_id' => $cityId, 'program_id' => $busy->id, 'responsible_employee_id' => $responsible]);
        }

        return ['busy' => $busy, 'idle' => $idle];
    });
}

/**
 * @return array<string, mixed>
 */
function recordProgramShowcaseCounts(): array
{
    return [
        'results' => DB::table('results')->count(),
        'indicators' => DB::table('indicators')->count(),
        'risks' => DB::table('risks')->count(),
        'proposals' => DB::table('proposals')->count(),
        'agreements' => DB::table('donor_proposal')->count(),
        'rows' => DB::table('proposal_locations')->count(),
        'city officers' => DB::table('meal_coverages')->where('scope_type', MealCoverageScope::City->value)->count(),
        'tasks' => DB::table('tasks')->where('source_type', 'proposal_location')->count(),
        'files' => DB::table('media')->where('mediable_type', 'proposal_location')->count(),
        'targets' => DB::table('plan_indicators')->whereNotNull('proposal_location_id')->count(),
        'row states' => ProposalLocation::query()->orderBy('id')->get()->map(fn (ProposalLocation $row): string => $row->state()->value)->all(),
        'proposal statuses' => DB::table('proposals')->orderBy('id')->pluck('status')->all(),
    ];
}

test('the record showcase fills every program, city and center once and records no activity', function () {
    Storage::fake('local');
    useFileKey(newFileKey());
    $this->travelTo('2026-12-01 10:00:00');
    ['busy' => $busy, 'idle' => $idle] = recordProgramShowcaseFixture();
    $activityBefore = Activity::query()->count();

    $this->seed(RecordProgramShowcaseSeeder::class);
    $first = recordProgramShowcaseCounts();

    foreach ([$busy, $idle] as $program) {
        $framework = DB::table('results')->whereNull('proposal_id')->where('program_id', $program->id);

        expect((clone $framework)->where('type', ResultType::Impact->value)->whereNull('parent_id')->count())->toBe(1)
            ->and(DB::table('indicators')->whereIn('result_id', (clone $framework)->select('id'))->count())->toBe(4)
            ->and(DB::table('risks')->where('program_id', $program->id)->count())->toBe(3)
            ->and(DB::table('risks')->where('program_id', $program->id)->where('likelihood', 3)->where('severity', 3)->count())->toBe(1);
    }

    $rows = ProposalLocation::query()->orderBy('id')->get();

    expect(ProposalLocation::query()->where('program_id', $idle->id)->count())->toBe(2)
        ->and($first['agreements'])->toBe(1)
        ->and($first['city officers'])->toBe(3)
        ->and($rows)->toHaveCount(4)
        ->and($rows->every(fn (ProposalLocation $row): bool => $row->target_beneficiaries > 0))->toBeTrue()
        ->and($first['tasks'])->toBe(12)
        // A center's own files are no longer added (spec 2026-12-09, decision 8).
        ->and($first['files'])->toBe(0)
        // Responsible acknowledged, grant dated, template confirmed; the ended grant's row is then stopped.
        ->and($first['row states'])->toBe(['running', 'stopped', 'running', 'running'])
        ->and($first['proposal statuses'])->toBe(['active', 'active', 'active'])
        ->and(Proposal::query()->whereNull('actual_date_end')->exists())->toBeFalse()
        ->and(DB::table('assignments')->where('status', 'acknowledged')->count())->toBe(4)
        ->and($rows->every(fn (ProposalLocation $row): bool => $row->targets()->exists()))->toBeTrue()
        ->and(Activity::query()->count())->toBe($activityBefore);

    $this->seed(RecordProgramShowcaseSeeder::class);

    expect(recordProgramShowcaseCounts())->toBe($first);
});

test('the record showcase writes nothing without a Super Admin', function () {
    $this->seed(RecordProgramShowcaseSeeder::class);

    expect(DB::table('risks')->count())->toBe(0)
        ->and(DB::table('meal_coverages')->count())->toBe(0);
});
