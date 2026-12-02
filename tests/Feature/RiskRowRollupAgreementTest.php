<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\Risk;
use App\Models\Strategy;
use App\Models\User;
use App\Notifications\Alerts\WeeklyDigestScanner;
use App\Support\StrategyRollup;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Y-13 / Y-18 (wave4/AGENT.md §8.8): the two figures that count risks — the
 * weekly digest's "open risks" per program and the strategies register's high
 * risks — are counted through the risk's location row. `risks.project_id` is
 * gone (Y-18), so the figures are pinned to the numbers the same three risks
 * gave when they were counted through the project: 1 open risk, 2 high risks.
 */

/**
 * The weekly program digest sentence sent to $user.
 */
function weeklyDigestSentence(User $user): string
{
    return collect(sentencesFor($user))->first(fn (string $sentence): bool => str_contains($sentence, 'this week')) ?? '';
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->managerEmployee = insertHrEmployee();
    $this->manager = userWithRole('Managers', $this->managerEmployee);

    Activity::withoutRecording(function (): void {
        $this->strategy = Strategy::factory()->create(['start_year' => 2026, 'end_year' => 2030]);
        $this->program = Program::factory()->create([
            'manager_id' => $this->managerEmployee,
            'strategy_id' => $this->strategy->id,
            'name_en' => 'WASH',
        ]);
        $this->row = placeRowFrom(['program_id' => $this->program->id, 'end_date' => '2027-12-31']);

        Risk::factory()->onRow($this->row)->rated(3, 3)->create(['happened' => true, 'solution' => null]);
        Risk::factory()->onRow($this->row)->rated(3, 3)->create(['happened' => true, 'solution' => 'Rerouted']);
        Risk::factory()->onRow($this->row)->rated(1, 2)->create();
    });
});

test('the weekly digest counts the open risks of a program through its rows', function () {
    expect(DB::table('risks')->where('proposal_location_id', $this->row->id)->count())->toBe(3);

    app(WeeklyDigestScanner::class)->scan(CarbonImmutable::parse('2026-09-21 08:00')); // Monday

    expect(weeklyDigestSentence($this->manager))->toContain('1 open risks');
});

test('the strategies register counts the high risks of a strategy through its rows', function () {
    $viewer = User::factory()->role('General Manager')->create();

    expect(StrategyRollup::for($viewer, [$this->strategy->id])[$this->strategy->id]['risks'])->toBe(2);
});

test('a risk no row could take is counted by neither figure, and is not invented anywhere', function () {
    Activity::withoutRecording(fn () => Risk::factory()->rated(3, 3)->create(['proposal_location_id' => null, 'happened' => true, 'solution' => null]));

    app(WeeklyDigestScanner::class)->scan(CarbonImmutable::parse('2026-09-21 08:00'));

    expect(weeklyDigestSentence($this->manager))->toContain('1 open risks')
        ->and(StrategyRollup::for(User::factory()->role('General Manager')->create(), [$this->strategy->id])[$this->strategy->id]['risks'])->toBe(2)
        ->and(DB::table('risks')->whereNull('proposal_location_id')->count())->toBe(1)
        ->and(ProposalLocation::query()->count())->toBe(1);
});
