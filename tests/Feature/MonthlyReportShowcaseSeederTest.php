<?php

use App\Enums\IndicatorMeasure;
use App\Enums\MonthlyReportStatus;
use App\Enums\ReopenRequestStatus;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\Indicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportReopenRequest;
use App\Models\MonthlyReportRisk;
use App\Models\NarrativeQuestion;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\Result;
use App\Models\User;
use Database\Seeders\MonthlyMatrixDemoSeeder;
use Database\Seeders\MonthlyReportShowcaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

test('the showcase seeder fills the monthly reports once, records no activity and leaves no grant behind', function () {
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);

    Activity::withoutRecording(function (): void {
        User::factory()->create();
        User::factory()->create();
        User::factory()->role('Super Admin')->create(['employee_id' => insertHrEmployee()]);
        $program = Program::factory()->create();
        $proposal = Proposal::factory()->running()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
        $output = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $program->id]);
        Result::factory()->create(['type' => ResultType::Output, 'proposal_id' => $proposal->id]);
        Result::factory()->create(['type' => ResultType::Activity, 'proposal_id' => $proposal->id]);
        $indicator = Indicator::factory()->create(['result_id' => $output->id, 'measure' => IndicatorMeasure::Numeric]);
        PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'city_id' => insertHrCity(), 'program_id' => $program->id, 'target' => '1200']);
        EvidenceType::factory(4)->create();
        NarrativeQuestion::factory()->monthly()->create();
    });
    $this->seed(MonthlyMatrixDemoSeeder::class);
    $activityBefore = Activity::query()->count();

    $this->seed(MonthlyReportShowcaseSeeder::class);
    $counts = fn (): array => [
        MonthlyReport::query()->whereHas('answers')->count(),
        MonthlyReportFile::query()->count(),
        MonthlyReportRisk::query()->count(),
        MonthlyReportReopenRequest::query()->orderBy('status')->pluck('status')->map->value->all(),
    ];
    $first = $counts();
    $this->seed(MonthlyReportShowcaseSeeder::class);

    $roleless = Activity::withoutRecording(fn (): User => User::factory()->create());
    $draft = MonthlyReport::query()->where('status', MonthlyReportStatus::Draft->value)->firstOrFail();

    expect($first[0])->toBe(MonthlyReport::query()->count())
        ->and($first[1])->toBeGreaterThan(0)
        ->and($first[2])->toBeGreaterThan(0)
        ->and($first[3])->toBe([ReopenRequestStatus::Denied->value, ReopenRequestStatus::Granted->value, ReopenRequestStatus::Pending->value])
        ->and(MonthlyReportAnswer::query()->whereNull('answer')->exists())->toBeFalse()
        ->and($counts())->toBe($first)
        ->and(Activity::query()->count())->toBe($activityBefore)
        ->and(Gate::forUser($roleless)->allows('update', $draft))->toBeFalse();
});
