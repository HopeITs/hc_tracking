<?php

use App\Enums\MonthlyReportStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateStatus;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\DonorReport;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReport;
use App\Models\NarrativeQuestion;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportFile;
use App\Models\ReportTemplate;
use App\Models\ReportTemplatePlacement;
use App\Models\Result;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Support\Locations\MonthlyReportsAtRows;
use App\Support\ReportTemplateQueue;
use Database\Seeders\RecordReportShowcaseSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

test('the record seeder fills templates, every active row months, report, donor report and task files once, quietly and without a lasting grant', function () {
    Storage::fake('local');
    $this->travelTo('2026-11-23 10:00:00');
    $admin = userWithRole('Super Admin', insertHrEmployee(firstNameEn: 'Youssef'));

    $unsetRow = Activity::withoutRecording(function (): ProposalLocation {
        foreach (range(1, 4) as $place) {
            placementFixture();
        }

        $program = Program::factory()->create();
        $cityId = insertHrCity();
        $project = Project::factory()->approved()->create(['program_id' => $program->id, 'city_id' => $cityId, 'center_id' => null, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $proposal = Proposal::factory()->create(['status' => ProposalStatus::Approved, 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31', 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
        $row = ProposalLocation::factory()->create(['proposal_id' => $proposal->id, 'city_id' => $cityId, 'program_id' => $program->id, 'project_id' => $project->id, 'status' => ProjectStatus::Active]);
        $library = LibraryIndicator::factory()->create(['frequency' => 'monthly', 'collected_by' => 'project_team', 'measure' => 'numeric', 'denominator_basis' => null]);
        $indicator = Indicator::factory()->create(['result_id' => Result::factory()->type(ResultType::Output)->create(['proposal_id' => $proposal->id, 'program_id' => null])->id, 'library_indicator_id' => $library->id, 'measure' => $library->measure]);
        PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'project_id' => $project->id, 'proposal_location_id' => $row->id, 'target' => '120']);

        Report::factory()->create();
        DonorReport::factory()->create();
        Task::factory()->create();
        NarrativeQuestion::factory()->monthly()->create();

        return $row;
    });
    $activityBefore = Activity::query()->count();

    $this->seed(RecordReportShowcaseSeeder::class);
    $counts = fn (): array => [
        ReportTemplate::query()->where('status', ReportTemplateStatus::Pending->value)->count(),
        ReportTemplatePlacement::query()->count(),
        MonthlyReport::query()->orderBy('report_template_id')->orderBy('period')->get()->map(fn (MonthlyReport $report): string => $report->status->value.($report->returned_at === null ? '' : '-returned'))->all(),
        ReportFile::query()->count(),
        DonorReport::query()->withCount('media')->get()->sum('media_count'),
        TaskAttachment::query()->count(),
    ];
    $first = $counts();
    $this->seed(RecordReportShowcaseSeeder::class);

    $confirmed = ReportTemplate::query()->whereNotNull('center_id')->where('status', ReportTemplateStatus::Confirmed->value)->sole();
    $unsetRowMonths = app(MonthlyReportsAtRows::class)->forRow($unsetRow->load('centers'))->map(fn (MonthlyReport $report): string => $report->period->format('Y-m'))->all();
    $months = $confirmed->monthlyReports()->where('period', '<=', '2026-11-01')->orderBy('period')->get();
    $roleless = Activity::withoutRecording(fn (): User => User::factory()->create());
    $ownReports = Report::query()->withoutGlobalScopes()->whereNull('monthly_report_id')->get();

    expect($first[0])->toBe(3)
        ->and($unsetRowMonths)->toContain('2026-01', '2026-11')
        ->and(ReportTemplateQueue::rowsFor($admin))->not->toBeEmpty()
        ->and($first[1])->toBeGreaterThan(0)
        ->and($months->last()->status)->toBe(MonthlyReportStatus::Draft)
        ->and($months->get($months->count() - 2)->status)->toBe(MonthlyReportStatus::Submitted)
        ->and($months->get($months->count() - 3)->returned_at)->not->toBeNull()
        ->and($months->first()->status)->toBe(MonthlyReportStatus::Validated)
        ->and($months->first()->answers()->exists())->toBeTrue()
        ->and($ownReports->every(fn (Report $report): bool => $report->files()->exists() && $report->key_achievements !== null))->toBeTrue()
        ->and(DonorReport::query()->whereDoesntHave('media')->exists())->toBeFalse()
        ->and(Task::query()->withoutGlobalScopes()->whereDoesntHave('attachments')->exists())->toBeFalse()
        ->and($counts())->toBe($first)
        ->and(Activity::query()->count())->toBe($activityBefore)
        ->and(Gate::forUser($roleless)->allows('report-templates.manage'))->toBeFalse();
});
