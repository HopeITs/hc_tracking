<?php

use App\Actions\DonorReports\SaveDonorReportSnapshot;
use App\Actions\FundingAgreements\DeleteFundingAgreement;
use App\Actions\Tasks\SyncReportTask;
use App\Enums\ReportAudience;
use App\Enums\ReportingPeriod;
use App\Models\Activity;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\Task;
use App\Support\Desk\DeskWork;
use Illuminate\Support\Str;

/*
| Special donor reports (2026-12-09): a `series` keeps a special report's
| versions apart from the regular report of the same agreement and months,
| and a pivot lists every agreement it covers.
*/

beforeEach(function () {
    $this->travelTo('2026-11-15 10:00:00');
    $this->actingAs(userWithRole('Public Relations Manager'));
});

/**
 * @return array<string, mixed>
 */
function specialRow(int $agreementId, string $series, ?int $responsible = null): array
{
    return [
        'title' => 'Special',
        'type' => 'narrative',
        'audience' => ReportAudience::Donor->value,
        'period_type' => ReportingPeriod::Custom->value,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'due_on' => '2026-11-30',
        'snapshot' => ['schema_version' => 1],
        'series' => $series,
        'responsible_employee_id' => $responsible,
    ];
}

test('a special report and a regular report of the same agreement and months are both version 1', function () {
    $agreement = Activity::withoutRecording(fn () => DonorProposal::factory()->create());

    $regular = SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, ''));
    $special = SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, (string) Str::uuid()));

    expect($regular->version)->toBe(1)
        ->and($special->version)->toBe(1)
        ->and($regular->isSpecial())->toBeFalse()
        ->and($special->isSpecial())->toBeTrue();
});

test('a special series adds versions only to itself', function () {
    $agreement = Activity::withoutRecording(fn () => DonorProposal::factory()->create());
    $series = (string) Str::uuid();

    $first = SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, $series));
    $second = SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, $series));

    expect($first->version)->toBe(1)->and($second->version)->toBe(2);
});

test('a special report does not release the regular report task', function () {
    $agreement = Activity::withoutRecording(fn () => DonorProposal::factory()->create());
    $responsible = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Owner');
    $regular = SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, '', $responsible));
    $series = (string) Str::uuid();
    SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, $series, $responsible));
    $special = SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, $series, $responsible));

    app(SyncReportTask::class)->handle($special->fresh());

    expect($special->version)->toBe(2)
        ->and(Task::query()->withoutGlobalScopes()->where('reportable_type', 'donor_report')->where('reportable_id', $regular->id)->count())->toBe(1);
});

test('agreements come back in pivot order', function () {
    $agreements = Activity::withoutRecording(fn () => DonorProposal::factory()->count(3)->create());
    $report = Activity::withoutRecording(fn () => DonorReport::factory()->composed()->special()->create(['donor_proposal_id' => $agreements[0]->id]));

    $report->agreements()->attach([
        $agreements[0]->id => ['sort' => 2],
        $agreements[1]->id => ['sort' => 0],
        $agreements[2]->id => ['sort' => 1],
    ]);

    expect($report->fresh()->agreements->pluck('id')->all())->toBe([$agreements[1]->id, $agreements[2]->id, $agreements[0]->id]);
});

test('an agreement inside a special report cannot be deleted, even when it is not the lead', function () {
    $this->actingAs(userWithRole('Financial'));
    [$lead, $second] = Activity::withoutRecording(fn () => DonorProposal::factory()->count(2)->create())->all();
    $report = Activity::withoutRecording(fn () => DonorReport::factory()->composed()->special()->create(['donor_proposal_id' => $lead->id]));
    $report->agreements()->attach([$lead->id => ['sort' => 0], $second->id => ['sort' => 1]]);

    expect(app(DeleteFundingAgreement::class)->handle($second->fresh()))->toBeFalse()
        ->and(DonorProposal::query()->whereKey($second->id)->exists())->toBeTrue();
});

test('the desk keeps one row per series', function () {
    $agreement = Activity::withoutRecording(fn () => DonorProposal::factory()->create());
    SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, ''));
    SaveDonorReportSnapshot::insertNextVersion($agreement->id, specialRow($agreement->id, (string) Str::uuid()));

    $rows = DeskWork::newestVersions(DonorReport::query()->orderByDesc('version')->get());

    expect($rows)->toHaveCount(2);
});
