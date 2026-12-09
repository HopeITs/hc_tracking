<?php

use App\Actions\DonorReports\RegenerateDonorReport;
use App\Actions\DonorReports\SaveSpecialDonorReport;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorReport;
use App\Models\Program;
use App\Models\ProposalReviewer;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/*
| Saving a special donor report (2026-12-09): one row for every ticked
| proposal (lead agreement + pivot), its own series, tracked like any donor
| report, and regenerated with the same choices.
*/

beforeEach(function () {
    $this->travelTo('2026-12-09 10:00:00');
    $this->responsible = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Owner');
    $this->user = userWithRole('Public Relations Manager');
    $this->actingAs($this->user);
    $this->program = Program::factory()->create(['name_en' => 'Protection']);
    $this->donor = Activity::withoutRecording(fn (): Donor => Donor::factory()->create(['is_internal' => false, 'name' => 'Northlight']));
    $this->a = specialReportProposal($this->program, $this->donor);
    $this->b = specialReportProposal($this->program, $this->donor);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function specialInput(array $overrides = []): array
{
    return [
        'programId' => test()->program->id,
        'proposalIds' => [test()->a['proposal']->id, test()->b['proposal']->id],
        'fromMonth' => '2026-01',
        'toMonth' => '2026-03',
        'settings' => ['parts' => ['indicators', 'narratives']],
        'title' => '',
        'audience' => 'donor',
        'dueOn' => '2026-12-31',
        'responsibleEmployeeId' => test()->responsible,
        'notes' => '',
        ...$overrides,
    ];
}

test('saving writes one report for all proposals', function () {
    $report = app(SaveSpecialDonorReport::class)->handle($this->user, specialInput());

    expect(DonorReport::query()->count())->toBe(1)
        ->and($report->isSpecial())->toBeTrue()
        ->and($report->program_id)->toBe($this->program->id)
        ->and($report->donor_proposal_id)->toBe($this->a['proposal']->donorProposals->first()->id)
        ->and($report->agreements->pluck('proposal_id')->all())->toBe([$this->a['proposal']->id, $this->b['proposal']->id])
        ->and($report->snapshot['schema_version'])->toBe(2)
        ->and($report->period_start->toDateString())->toBe('2026-01-01')
        ->and($report->period_end->toDateString())->toBe('2026-03-31')
        ->and($report->title)->toBe(__('donor_reports.special.default_title', ['donor' => 'Northlight', 'period' => 'Jan 2026 – Mar 2026']))
        ->and(Task::query()->withoutGlobalScopes()->where('reportable_type', 'donor_report')->where('reportable_id', $report->id)->count())->toBe(1);
});

test('a responsible person is required', function () {
    expect(fn () => app(SaveSpecialDonorReport::class)->handle($this->user, specialInput(['responsibleEmployeeId' => null])))
        ->toThrow(ValidationException::class, __('donor_reports.special.responsible_required'));
});

test('a proposal that left Active is refused at save', function () {
    $this->b['proposal']->forceFill(['status' => ProposalStatus::Completed])->save();

    expect(fn () => app(SaveSpecialDonorReport::class)->handle($this->user, specialInput()))
        ->toThrow(ValidationException::class, '“'.$this->b['proposal']->name.'”');
    expect(DonorReport::query()->count())->toBe(0);
});

test('all centers hidden is refused', function () {
    $id = $this->a['proposal']->id;

    expect(fn () => app(SaveSpecialDonorReport::class)->handle($this->user, specialInput(['settings' => [
        'parts' => ['indicators'],
        'hidden_centers' => [$id => [$this->a['center']->id]],
    ]])))->toThrow(ValidationException::class, __('donor_reports.special.no_centers'));
});

test('regenerate keeps the series, the choices and the proposals', function () {
    $first = app(SaveSpecialDonorReport::class)->handle($this->user, specialInput());

    $second = app(RegenerateDonorReport::class)->handle($first->fresh(), $this->user);

    expect($second->version)->toBe(2)
        ->and($second->series)->toBe($first->series)
        ->and($second->program_id)->toBe($this->program->id)
        ->and($second->snapshot['settings'])->toBe($first->snapshot['settings'])
        ->and($second->agreements->pluck('id')->all())->toBe($first->agreements->pluck('id')->all());
});

test('regenerate cuts months a shortened grant no longer covers', function () {
    $first = app(SaveSpecialDonorReport::class)->handle($this->user, specialInput(['fromMonth' => '2026-01', 'toMonth' => '2026-06']));
    $this->b['proposal']->forceFill(['actual_date_end' => '2026-03-31'])->saveQuietly();
    $this->a['proposal']->forceFill(['actual_date_end' => '2026-03-31'])->saveQuietly();

    $second = app(RegenerateDonorReport::class)->handle($first->fresh(), $this->user);

    expect($second->version)->toBe(2)
        ->and($second->snapshot['period']['end'])->toBe('2026-03-31');
});

test('a report saved with Finance is regenerated only by someone who may see money', function () {
    $report = app(SaveSpecialDonorReport::class)->handle($this->user, specialInput(['settings' => ['parts' => ['indicators', 'finance']]]));
    $meal = Activity::withoutRecording(fn (): User => User::factory()->create());
    $meal->givePermissionTo(['reports.aggregate', 'proposals.view']);

    expect($meal->can('regenerate', $report->fresh()))->toBeFalse()
        ->and($this->user->can('regenerate', $report->fresh()))->toBeTrue();
});

test('regenerate needs view on every proposal', function () {
    $report = app(SaveSpecialDonorReport::class)->handle($this->user, specialInput());
    $lead = $this->a['proposal'];
    $reviewer = Activity::withoutRecording(fn (): User => User::factory()->create(['employee_id' => insertHrEmployee(firstNameEn: 'Rev', lastNameEn: 'Iewer')]));
    $reviewer->givePermissionTo(['reports.aggregate']);
    Activity::withoutRecording(fn () => ProposalReviewer::factory()->create(['proposal_id' => $lead->id, 'employee_id' => $reviewer->employee_id]));

    expect($reviewer->can('view', $lead))->toBeTrue()
        ->and($reviewer->can('regenerate', $report->fresh()))->toBeFalse();
    expect(fn () => app(RegenerateDonorReport::class)->handle($report->fresh(), $reviewer))->toThrow(AuthorizationException::class);
});
