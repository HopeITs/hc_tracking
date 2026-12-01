<?php

use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\StrategicPlan;
use App\Models\Strategy;
use App\Models\TransfersTracking;
use App\Models\User;
use Database\Seeders\RecordProposalShowcaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/**
 * A Super Admin, the MEAL and Finance review slots held, the Media, Finance
 * and Logistics departments, a 2026-2027 strategy with one program whose
 * framework has a library-linked indicator, and three proposals: one running
 * on a row of that program with a 100,000 agreement, one in concept note
 * review with no row, and one the donor rejected.
 *
 * @return array{running: Proposal, review: Proposal, rejected: Proposal, agreement: DonorProposal, program: Program}
 */
function recordShowcase(): array
{
    test()->travelTo('2026-12-01 10:00:00');
    test()->seed(RolesAndPermissionsSeeder::class);
    User::factory()->role('Super Admin')->create(['employee_id' => insertHrEmployee()]);
    holdChangeReviewSlots();

    foreach (['Communication' => 'Comm', 'Finance' => 'Fin', 'Logistic' => 'Logi'] as $name => $code) {
        DB::connection('hr')->table('departments')->insert(['name' => $name, 'code' => $code]);
    }

    return Activity::withoutRecording(function (): array {
        $strategy = Strategy::factory()->create(['start_year' => 2026, 'end_year' => 2027]);
        $program = Program::factory()->create(['strategy_id' => $strategy->id]);
        $outcome = Result::factory()->type(ResultType::Outcome)->create(['program_id' => $program->id]);
        $output = Result::factory()->type(ResultType::Output)->create(['program_id' => $program->id, 'parent_id' => $outcome->id]);
        Indicator::factory()->create(['result_id' => $output->id, 'library_indicator_id' => LibraryIndicator::factory()->create()->id]);

        $running = Proposal::factory()->running()->create(['planned_date_begin' => '2026-03-01', 'planned_date_end' => '2027-02-28']);
        ProposalLocation::factory()->create(['proposal_id' => $running->id, 'program_id' => $program->id, 'city_wide' => true]);
        $agreement = DonorProposal::factory()->create(['proposal_id' => $running->id, 'budget' => 100000]);

        return [
            'running' => $running,
            'review' => Proposal::factory()->create(['status' => ProposalStatus::ConceptNoteReview]),
            'rejected' => Proposal::factory()->create(['status' => ProposalStatus::Rejected]),
            'agreement' => $agreement,
            'program' => $program,
        ];
    });
}

/**
 * @return array{results: int, activities: int, risks: int, targets: int, department tasks: int, documents: int, history: int, reviewers: int}
 */
function recordShowcasePanels(Proposal $proposal): array
{
    return [
        'results' => Result::query()->where('proposal_id', $proposal->id)->where('type', '!=', ResultType::Activity->value)->count(),
        'activities' => Result::query()->where('proposal_id', $proposal->id)->where('type', ResultType::Activity->value)->count(),
        'risks' => DB::table('risks')->where('proposal_id', $proposal->id)->count(),
        'targets' => DB::table('plan_indicators')->where('source_type', 'proposal')->where('source_id', $proposal->id)->count(),
        'department tasks' => DB::table('tasks')->where('source_type', 'proposal')->where('source_id', $proposal->id)->whereNotNull('department_id')->count(),
        'documents' => DB::table('media')->where('mediable_type', 'proposal')->where('mediable_id', $proposal->id)->count(),
        'history' => DB::table('proposal_status_notes')->where('proposal_id', $proposal->id)->count(),
        'reviewers' => DB::table('proposal_reviewers')->where('proposal_id', $proposal->id)->count(),
    ];
}

test('a running proposal gets every panel filled, its agreement a full schedule and reports', function () {
    ['running' => $running, 'agreement' => $agreement] = recordShowcase();
    $activityBefore = Activity::query()->count();

    $this->seed(RecordProposalShowcaseSeeder::class);

    expect(recordShowcasePanels($running))->toBe([
        'results' => 2,
        'activities' => 1,
        'risks' => 3,
        'targets' => 1,
        'department tasks' => 3,
        'documents' => 3,
        'history' => 7,
        'reviewers' => 2,
    ])
        ->and(DB::table('funding_agreement_installments')->where('funding_agreement_id', $agreement->id)->orderBy('sequence')->pluck('amount')->all())
        ->toBe(['40000.00', '35000.00', '25000.00'])
        ->and(DB::table('donor_reports')->where('donor_proposal_id', $agreement->id)->whereNull('snapshot')->orderBy('id')->pluck('type')->all())
        ->toBe(['narrative', 'narrative', 'financial'])
        ->and(DB::table('donor_reports')->where('donor_proposal_id', $agreement->id)->whereNotNull('snapshot')->pluck('period_end')->all())
        ->toBe(['2026-05-31'])
        ->and(Activity::query()->count())->toBe($activityBefore)
        ->and(Notification::getFacadeRoot())->not->toBeInstanceOf(NotificationFake::class);
});

test('a proposal under review gets its own framework and plan but no money, and a rejected one no plan work', function () {
    ['review' => $review, 'rejected' => $rejected] = recordShowcase();

    $this->seed(RecordProposalShowcaseSeeder::class);

    expect(recordShowcasePanels($review))->toBe([
        'results' => 3,
        'activities' => 2,
        'risks' => 3,
        'targets' => 0,
        'department tasks' => 3,
        'documents' => 1,
        'history' => 2,
        'reviewers' => 2,
    ])
        ->and(DB::table('donor_proposal')->where('proposal_id', $review->id)->exists())->toBeFalse()
        ->and(recordShowcasePanels($rejected)['department tasks'])->toBe(0)
        ->and(recordShowcasePanels($rejected)['history'])->toBe(7);
});

test('every donor gets its contact details and the strategy program its plan', function () {
    ['program' => $program] = recordShowcase();
    $donor = Activity::withoutRecording(fn (): Donor => Donor::factory()->create(['contact_person' => null, 'email' => null, 'phone' => null]));

    $this->seed(RecordProposalShowcaseSeeder::class);

    expect(Donor::query()->whereNull('contact_person')->orWhereNull('last_contacted_on')->orWhereNull('next_step')->count())->toBe(0)
        ->and($donor->fresh()->email)->not->toBeNull()
        ->and(StrategicPlan::query()->where('program_id', $program->id)->value('status')?->value)->toBe('approved');
});

test('transfers pay each installment in every state and an agreement that already has one is left alone', function () {
    recordShowcase();
    [$pastAgreement, $currentAgreement, $recordedAgreement] = Activity::withoutRecording(function (): array {
        Account::factory()->create(['currency' => 'USD']);
        $agreementFor = fn (string $begin, string $end, int $id): DonorProposal => DonorProposal::factory()->create([
            'id' => $id,
            'proposal_id' => Proposal::factory()->running()->create(['planned_date_begin' => $begin, 'planned_date_end' => $end])->id,
            'budget' => 10000,
            'currency' => 'USD',
        ]);
        $recorded = $agreementFor('2026-01-01', '2026-12-31', 9010);
        TransfersTracking::factory()->create(['donor_proposal_id' => $recorded->id]);

        return [$agreementFor('2026-03-01', '2027-02-28', 9002), $agreementFor('2026-10-01', '2027-10-01', 9006), $recorded];
    });
    $states = fn (DonorProposal $agreement): array => TransfersTracking::query()
        ->where('donor_proposal_id', $agreement->id)
        ->orderBy('scheduled_date')
        ->get()
        ->map(fn (TransfersTracking $transfer): string => $transfer->state().' '.$transfer->payment_amount)
        ->all();

    $this->seed(RecordProposalShowcaseSeeder::class);

    expect($states($pastAgreement))->toBe(['received 4000.00', 'received 1750.00', 'late 2500.00'])
        ->and($states($currentAgreement))->toBe(['received 4000.00', 'upcoming 3500.00', 'upcoming 2500.00'])
        ->and(TransfersTracking::query()->where('donor_proposal_id', $recordedAgreement->id)->count())->toBe(1);
});

test('an ended grant gets its actual dates and composed reports, and a donor without an agreement a showcase grant', function () {
    recordShowcase();
    [$ended, $donor] = Activity::withoutRecording(function (): array {
        $proposal = Proposal::factory()->running()->create(['planned_date_begin' => '2025-01-01', 'planned_date_end' => '2025-12-31', 'actual_date_begin' => null]);
        DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => 12000]);

        return [$proposal, Donor::factory()->create()];
    });

    $this->seed(RecordProposalShowcaseSeeder::class);

    $reports = DB::table('donor_reports')
        ->whereIn('donor_proposal_id', DonorProposal::query()->where('proposal_id', $ended->id)->select('id'))
        ->orderBy('id')
        ->get();
    $grant = Proposal::query()->where('internal_project_number', 'HC-SHOWCASE-D'.$donor->id)->sole();
    $agreement = DonorProposal::query()->where('proposal_id', $grant->id)->sole();

    expect([$ended->fresh()->actual_date_begin->toDateString(), $ended->fresh()->actual_date_end->toDateString()])->toBe(['2025-01-01', '2025-12-31'])
        ->and($reports->map(fn (object $report): string => $report->title.($report->snapshot === null ? '' : ' (composed '.$report->period_start.' to '.$report->period_end.')'))->all())
        ->toBe([
            'Interim narrative report',
            'First quarter narrative report (composed 2025-01-01 to 2025-03-31)',
            'Final narrative report (composed 2025-01-01 to 2025-12-31)',
            'Final financial report (composed 2025-01-01 to 2025-12-31)',
        ])
        ->and($grant->name)->toBe('Showcase grant — '.$donor->name)
        ->and($grant->status)->toBe(ProposalStatus::Approved)
        ->and($agreement->installments()->count())->toBe(3)
        ->and(TransfersTracking::query()->where('donor_proposal_id', $agreement->id)->exists())->toBeTrue();
});

test('a second run writes nothing more', function () {
    recordShowcase();
    $this->seed(RecordProposalShowcaseSeeder::class);
    $counts = fn (): array => collect([
        'results', 'indicators', 'risks', 'plan_indicators', 'funding_agreement_installments', 'donor_reports',
        'tasks', 'media', 'proposal_status_notes', 'proposal_reviewers', 'strategic_plans', 'donors', 'transfers_tracking', 'proposals', 'donor_proposal',
    ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    $first = $counts();

    $this->seed(RecordProposalShowcaseSeeder::class);

    expect($counts())->toBe($first);
});
