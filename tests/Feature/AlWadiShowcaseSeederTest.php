<?php

use App\Models\Activity;
use App\Models\DonorProposal;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\Result;
use App\Models\Risk;
use App\Models\Task;
use App\Models\TransfersTracking;
use Database\Seeders\AlWadiShowcaseSeeder;

/**
 * @return array{0: ProposalLocation, 1: Proposal}
 */
function alWadiPlace(): array
{
    return Activity::withoutRecording(function (): array {
        foreach (['Rana', 'Sami', 'Lina', 'Omar'] as $name) {
            userWithRole('General Manager', insertHrEmployee(firstNameEn: $name, lastNameEn: 'Darwish'));
        }
        $proposal = Proposal::factory()->create(['name' => 'Al-Wadi Training Center - GIZ']);
        $place = placeRowFrom(['user_id' => insertHrEmployee()], proposal: $proposal);
        DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => 100000]);

        return [$place, $proposal];
    });
}

test('the Al-Wadi showcase fills every section of the center and its proposal, and a second run adds nothing', function () {
    [$place, $proposal] = alWadiPlace();

    $this->seed(AlWadiShowcaseSeeder::class);

    $counts = fn (): array => [
        'framework' => Result::query()->where('proposal_id', $proposal->id)->count(),
        'targets' => PlanIndicator::query()->where('source_type', 'proposal')->where('source_id', $proposal->id)->count(),
        'reports' => Report::query()->whereIn('plan_indicator_id', PlanIndicator::query()->where('source_id', $proposal->id)->select('id'))->count(),
        'tranches' => TransfersTracking::query()->count(),
        'tasks' => Task::query()->whereIn('source_type', ['proposal_location', 'proposal'])->count(),
        'risks' => Risk::query()->where('proposal_location_id', $place->id)->count(),
        'monthly reports' => MonthlyReport::query()->whereHas('template.proposals', fn ($query) => $query->whereKey($proposal->id))->count(),
        'proposal files' => DB::table('media')->where('mediable_type', 'proposal')->where('mediable_id', $proposal->id)->count(),
        'status history' => DB::table('proposal_status_notes')->where('proposal_id', $proposal->id)->count(),
        'reviewers' => DB::table('proposal_reviewers')->where('proposal_id', $proposal->id)->count(),
    ];

    expect($first = $counts())->toBe([
        'framework' => 8,
        'targets' => 9,
        'reports' => 18,
        'tranches' => 2, // the third installment is still to come and has no transfer yet
        'tasks' => 9,
        'risks' => 3,
        'monthly reports' => 6,
        'proposal files' => 5,
        'status history' => 7,
        'reviewers' => 4,
    ]);

    $this->seed(AlWadiShowcaseSeeder::class);

    expect($counts())->toBe($first)
        ->and($place->fresh()->isWaitingForResponsible())->toBeFalse()
        ->and($place->fresh()->isWaitingForTemplate())->toBeFalse();
});

test('the Al-Wadi showcase writes nothing when the center is missing', function () {
    $this->seed(AlWadiShowcaseSeeder::class);

    expect(Result::query()->count())->toBe(0);
});
