<?php

use App\Enums\IndicatorMeasure;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\Indicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalChangeRequest;
use App\Models\Result;
use App\Models\RiskLibrary;
use App\Models\StrategicPlan;
use App\Models\Strategy;
use App\Models\User;
use App\Notifications\Alerts\NotificationSettings;
use App\Support\EmployeeProfile;
use Database\Seeders\ProposalStrategyShowcaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;

/**
 * A Super Admin, HR holders of the MEAL and Senior Financial Manager
 * positions, six donor-approved proposals among sixteen, and a 2026-2027
 * strategy with eight programs that each have one framework indicator.
 *
 * @return array{admin: User, mealPosition: int}
 */
function proposalStrategyShowcase(): array
{
    test()->travelTo('2026-12-01 10:00:00');
    test()->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->role('Super Admin')->create(['employee_id' => insertHrEmployee()]);

    $financeEmployee = insertHrEmployee(firstNameEn: 'Fadi', lastNameEn: 'Finance');
    insertHrContract($financeEmployee, insertHrPosition(insertHrDepartment('Finance'), 'Senior Financial Manager'));
    userWithRole('Financial', $financeEmployee);

    $mealEmployee = insertHrEmployee(firstNameEn: 'Maha', lastNameEn: 'Manager');
    $mealPosition = insertHrPosition(insertHrDepartment('Monitoring & Evaluation'), 'MEAL Manager');
    insertHrContract($mealEmployee, $mealPosition);
    userWithRole('MEAL', $mealEmployee);

    EmployeeProfile::forgetRememberedLookup();

    Activity::withoutRecording(function (): void {
        Donor::factory(4)->create();
        Proposal::factory(6)->running()->create();
        Proposal::factory(10)->create();

        $strategy = Strategy::factory()->create(['start_year' => 2026, 'end_year' => 2027]);

        foreach (range(1, 8) as $index) {
            $program = Program::factory()->create(['strategy_id' => $strategy->id]);
            $outcome = Result::factory()->type(ResultType::Outcome)->create(['program_id' => $program->id]);
            Indicator::factory()->create(['result_id' => $outcome->id, 'measure' => IndicatorMeasure::Numeric]);
        }
    });

    return ['admin' => $admin, 'mealPosition' => $mealPosition];
}

test('the showcase fills change requests, strategic plans, the risk library and to-dos in every state without recording activity', function () {
    ['admin' => $admin] = proposalStrategyShowcase();
    $activityBefore = Activity::query()->count();

    $this->seed(ProposalStrategyShowcaseSeeder::class);

    $requests = ProposalChangeRequest::query()->with('reviews')->orderBy('id')->get();
    $verdicts = $requests->map(fn (ProposalChangeRequest $request): array => [
        $request->status->value,
        $request->reviews->sortBy('slot')->map(fn ($review): string => $review->verdict?->value ?? 'waiting')->values()->all(),
    ])->all();

    expect($verdicts)->toBe([
        ['pending', ['waiting', 'waiting']],
        ['pending', ['no_objection', 'waiting']],
        ['pending', ['no_objection', 'remarks']],
        ['approved', ['no_objection', 'no_objection']],
        ['rejected', ['remarks', 'waiting']],
        ['rejected', ['waiting', 'waiting']],
    ])
        ->and($requests->last()->decision_note)->toBe(__('proposals.change_request_withdrawn_note'));

    $plans = StrategicPlan::query()->orderBy('id')->get();

    expect($plans->map(fn (StrategicPlan $plan): string => $plan->sent_back_reason === null ? $plan->status->value : 'sent back')->all())
        ->toBe(['approved', 'approved', 'submitted', 'submitted', 'sent back', 'sent back', 'draft', 'draft'])
        ->and(DB::table('strategic_plan_years')->count())->toBe(16)
        ->and(DB::table('strategic_plan_targets')->count())->toBe(16);

    expect(RiskLibrary::query()->count())->toBe(15)
        ->and(RiskLibrary::query()->where('is_active', false)->count())->toBe(2)
        ->and($admin->todos()->count())->toBe(8)
        ->and($admin->todos()->where('is_done', true)->count())->toBe(3)
        ->and(Activity::query()->count())->toBe($activityBefore);
});

test('a second showcase run writes nothing more, partners included', function () {
    proposalStrategyShowcase();
    $this->seed(ProposalStrategyShowcaseSeeder::class);
    $counts = fn (): array => collect([
        'proposal_change_requests', 'proposal_change_request_reviews', 'proposal_partner', 'strategic_plans',
        'strategic_plan_years', 'strategic_plan_targets', 'risk_library', 'user_todos', 'notification_settings',
    ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    $first = $counts();

    $this->seed(ProposalStrategyShowcaseSeeder::class);

    expect($first['proposal_partner'])->toBe(19)
        ->and($counts())->toBe($first);
});

test('the showcase leaves reviewer slots that are already set alone', function () {
    ['mealPosition' => $mealPosition] = proposalStrategyShowcase();
    $slots = ['meal_manager' => $mealPosition, 'finance_manager' => null, 'fundraising_manager' => null, 'ceo' => null];
    app(NotificationSettings::class)->save(['proposal_default_reviewers' => $slots]);

    $this->seed(ProposalStrategyShowcaseSeeder::class);

    expect(json_decode(DB::table('notification_settings')->where('key', 'proposal_default_reviewers')->value('value'), true))->toBe($slots);
});
