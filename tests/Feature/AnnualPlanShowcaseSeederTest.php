<?php

use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Database\Seeders\AnnualPlanShowcaseSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * The two proposals the showcase plans for here, by their real slugs: one
 * live plan (Micro Project, one centre) and one fresh draft (Family to
 * Family). The other showcase proposals are missing and skipped.
 */
function annualPlanShowcaseFixture(): void
{
    userWithRole('Super Admin', insertHrEmployee());

    Activity::withoutRecording(function (): void {
        foreach (['micro-projects-cp' => 2, 'family-to-family-cp' => 4] as $slug => $programId) {
            $manager = insertHrEmployee(firstNameEn: 'Rana');
            $responsible = insertHrEmployee(firstNameEn: 'Omar');
            User::factory()->create(['employee_id' => $manager]);
            User::factory()->create(['employee_id' => $responsible]);
            Program::factory()->create(['id' => $programId, 'manager_id' => $manager]);

            $impact = insertResult(programId: $programId, type: ResultType::Impact, statement: 'Families earn a stable income.');
            $outcome = insertResult($impact, $programId, ResultType::Outcome, 'Entrepreneurs keep their projects running.');
            insertResult($outcome, $programId, ResultType::Output, 'Entrepreneurs trained and coached.');

            $proposal = Proposal::factory()->create(['slug' => $slug, 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
            ProposalLocation::factory()->create(['proposal_id' => $proposal->id, 'program_id' => $programId, 'responsible_employee_id' => $responsible]);
        }
    });
}

/**
 * @return array<string, mixed>
 */
function annualPlanShowcaseCounts(): array
{
    return [
        'plans' => DB::table('activity_plans')->join('proposals', 'proposals.id', '=', 'activity_plans.proposal_id')
            ->orderBy('proposals.slug')->pluck('activity_plans.status', 'proposals.slug')->all(),
        'updates' => DB::table('plan_updates')->orderBy('month')->pluck('status')->all(),
        'resent' => DB::table('plan_updates')->where('resent', true)->count(),
        'items' => DB::table('activity_plan_items')->count(),
        'schedules' => DB::table('activity_schedules')->count(),
        'follow-ups' => DB::table('activity_plan_follow_ups')->count(),
        'milestones' => DB::table('activity_plan_milestones')->count(),
        'files' => DB::table('plan_update_files')->count(),
        'weeks' => DB::table('plan_update_weeks')->count(),
        'numbers' => DB::table('plan_update_numbers')->count(),
    ];
}

test('the annual plan showcase builds plans in their states with monthly updates, records no activity, and a second run changes nothing', function () {
    Storage::fake('local');
    $this->travelTo('2026-12-01 12:00:00');
    annualPlanShowcaseFixture();
    $activityBefore = Activity::query()->count();

    $this->seed(AnnualPlanShowcaseSeeder::class);
    $first = annualPlanShowcaseCounts();

    expect($first['plans'])->toBe(['family-to-family-cp' => 'draft', 'micro-projects-cp' => 'approved'])
        // January to September seen (March returned once and sent again), October returned by the MEAL manager.
        ->and($first['updates'])->toBe([...array_fill(0, 9, 'seen'), 'returned'])
        ->and($first['resent'])->toBe(1)
        ->and($first['items'])->toBe(3)
        ->and($first['follow-ups'])->toBe(2)
        ->and($first['milestones'])->toBe(3)
        ->and($first['files'])->toBe(20)
        ->and($first['schedules'])->toBeGreaterThan(0)
        ->and($first['weeks'])->toBeGreaterThan(0)
        ->and($first['numbers'])->toBeGreaterThan(0)
        ->and(Storage::disk('local')->allFiles('plan-updates'))->toHaveCount(20)
        ->and(Activity::query()->count())->toBe($activityBefore);

    $this->seed(AnnualPlanShowcaseSeeder::class);

    expect(annualPlanShowcaseCounts())->toBe($first);
});

test('the annual plan showcase writes nothing without a Super Admin', function () {
    $this->seed(AnnualPlanShowcaseSeeder::class);

    expect(DB::table('activity_plans')->count())->toBe(0);
});
