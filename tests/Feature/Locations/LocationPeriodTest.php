<?php

declare(strict_types=1);

use App\Enums\AssignmentStatus;
use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Models\HrCenter;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use Carbon\CarbonImmutable;

/**
 * A center has no lifecycle of its own (spec 2026-12-09 §6.2): where it
 * stands is read from facts — the proposal, the responsible's answer, MEAL's
 * template and the joined / stopped dates, per HR center or on the row. Each
 * case checks the PHP answer (`state()`) against its SQL twin (the
 * `running()`, `stopped()` and `open()` scopes), so the two never drift.
 */
function grantFor2026(array $attributes = []): Proposal
{
    return Proposal::factory()->running()->create([
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
        ...$attributes,
    ]);
}

/**
 * @return array{running: bool, stopped: bool, open: bool}
 */
function scopesSay(ProposalLocation $row, string $on): array
{
    $day = CarbonImmutable::parse($on);

    return [
        'running' => ProposalLocation::query()->running($day)->whereKey($row->id)->exists(),
        'stopped' => ProposalLocation::query()->stopped($day)->whereKey($row->id)->exists(),
        'open' => ProposalLocation::query()->open()->whereKey($row->id)->exists(),
    ];
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15'));
});

test('a center on a funded proposal with an accepted responsible and a confirmed template runs', function () {
    $row = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026()->id]);

    expect($row->fresh()->state())->toBe(LocationState::Running)
        ->and($row->fresh()->isRunning())->toBeTrue()
        ->and(scopesSay($row, '2026-06-15'))->toBe(['running' => true, 'stopped' => false, 'open' => true])
        ->and($row->fresh()->periodStart()?->toDateString())->toBe('2026-01-01')
        ->and($row->fresh()->periodEnd()?->toDateString())->toBe('2026-12-31');
});

test('the gates come in order: funding, the responsible, then the template', function () {
    $pipeline = ProposalLocation::factory()->complete()->create(['proposal_id' => Proposal::factory()->create()->id]);
    $waitingResponsible = ProposalLocation::factory()->complete()->create(['proposal_id' => grantFor2026()->id]);
    $waitingTemplate = ProposalLocation::factory()->approved()->create(['proposal_id' => grantFor2026()->id]);
    $declined = ProposalLocation::factory()->ownerRejected()->create(['proposal_id' => grantFor2026()->id]);

    expect($pipeline->fresh()->state())->toBe(LocationState::NotFunded)
        ->and($waitingResponsible->fresh()->state())->toBe(LocationState::WaitingForResponsible)
        ->and($waitingTemplate->fresh()->state())->toBe(LocationState::WaitingForTemplate)
        ->and($declined->fresh()->state())->toBe(LocationState::Declined);

    foreach ([$pipeline, $waitingResponsible, $waitingTemplate, $declined] as $row) {
        expect(scopesSay($row, '2026-06-15')['running'])->toBeFalse()
            ->and($row->fresh()->isRunning())->toBeFalse();
    }
});

test('a center that joins late has not started until its joined date, then runs', function () {
    $row = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026()->id, 'joined_on' => '2026-07-01']);

    expect($row->fresh()->state(CarbonImmutable::parse('2026-06-30')))->toBe(LocationState::NotStarted)
        ->and(scopesSay($row, '2026-06-30')['running'])->toBeFalse()
        ->and($row->fresh()->state(CarbonImmutable::parse('2026-07-01')))->toBe(LocationState::Running)
        ->and(scopesSay($row, '2026-07-01')['running'])->toBeTrue()
        ->and($row->fresh()->periodStart()?->toDateString())->toBe('2026-07-01');
});

test('a stopped center runs through its stop date and is stopped from the day after', function () {
    $row = ProposalLocation::factory()->active()->create([
        'proposal_id' => grantFor2026()->id,
        'stopped_on' => '2026-06-15',
        'stopped_reason' => 'Closed by HR',
    ]);

    expect($row->fresh()->state(CarbonImmutable::parse('2026-06-15')))->toBe(LocationState::Running)
        ->and(scopesSay($row, '2026-06-15'))->toBe(['running' => true, 'stopped' => false, 'open' => true])
        ->and($row->fresh()->state(CarbonImmutable::parse('2026-06-16')))->toBe(LocationState::Stopped)
        ->and(scopesSay($row, '2026-06-16')['running'])->toBeFalse()
        ->and(scopesSay($row, '2026-06-16')['stopped'])->toBeTrue()
        ->and($row->fresh()->periodEnd()?->toDateString())->toBe('2026-06-15');

    $this->travelTo(CarbonImmutable::parse('2026-06-16'));

    expect($row->fresh()->isOpen())->toBeFalse()
        ->and(ProposalLocation::query()->open()->whereKey($row->id)->exists())->toBeFalse();
});

test('a row with two HR centers keeps running while one of them runs, and stops when both have', function () {
    $row = ProposalLocation::factory()->withCenters(2)->active()->create(['proposal_id' => grantFor2026()->id]);
    [$first, $second] = $row->centerIds();
    $row->centers()->where('center_id', $first)->update(['stopped_on' => '2026-03-31', 'stopped_reason' => 'Closed by HR']);

    expect($row->fresh()->state())->toBe(LocationState::Running)
        ->and(scopesSay($row, '2026-06-15'))->toBe(['running' => true, 'stopped' => false, 'open' => true])
        ->and($row->fresh()->periodForCenter($first)[1]?->toDateString())->toBe('2026-03-31')
        ->and($row->fresh()->periodForCenter($second)[1]?->toDateString())->toBe('2026-12-31')
        ->and($row->fresh()->centers->firstWhere('center_id', $first)->hasStopped())->toBeTrue();

    $row->centers()->where('center_id', $second)->update(['stopped_on' => '2026-05-31']);

    expect($row->fresh()->state())->toBe(LocationState::Stopped)
        ->and(scopesSay($row, '2026-06-15'))->toBe(['running' => false, 'stopped' => true, 'open' => false])
        ->and($row->fresh()->periodEnd()?->toDateString())->toBe('2026-05-31');
});

test('a row stop date is ignored once the row has HR centers', function () {
    $row = ProposalLocation::factory()->withCenters()->active()->create(['proposal_id' => grantFor2026()->id, 'stopped_on' => '2026-02-01']);

    expect($row->fresh()->state())->toBe(LocationState::Running)
        ->and(scopesSay($row, '2026-06-15')['running'])->toBeTrue()
        ->and(scopesSay($row, '2026-06-15')['stopped'])->toBeFalse();
});

test('a center ends with its proposal: final reports, completion, or a period that ran out', function () {
    $finalReports = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026(['status' => ProposalStatus::FinalReports])->id]);
    $ranOut = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026(['planned_date_end' => '2026-05-31'])->id]);
    $extended = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026([
        'planned_date_end' => '2026-05-31', 'actual_date_end' => '2026-05-31', 'extended_date_end' => '2026-09-30',
    ])->id]);

    expect($finalReports->fresh()->state())->toBe(LocationState::Ended)
        ->and(scopesSay($finalReports, '2026-06-15'))->toBe(['running' => false, 'stopped' => false, 'open' => false])
        ->and($ranOut->fresh()->state())->toBe(LocationState::Ended)
        ->and(scopesSay($ranOut, '2026-06-15'))->toBe(['running' => false, 'stopped' => false, 'open' => false])
        ->and($extended->fresh()->state())->toBe(LocationState::Running)
        ->and(scopesSay($extended, '2026-06-15')['running'])->toBeTrue()
        ->and($extended->fresh()->periodEnd()?->toDateString())->toBe('2026-09-30');
});

test('a center of a rejected proposal is not open, a pipeline one still is', function () {
    $rejected = ProposalLocation::factory()->complete()->create(['proposal_id' => Proposal::factory()->create(['status' => ProposalStatus::Rejected])->id]);
    $pipeline = ProposalLocation::factory()->complete()->create(['proposal_id' => Proposal::factory()->create()->id]);

    expect($rejected->fresh()->isOpen())->toBeFalse()
        ->and(ProposalLocation::query()->open()->whereKey($rejected->id)->exists())->toBeFalse()
        ->and($pipeline->fresh()->isOpen())->toBeTrue()
        ->and(ProposalLocation::query()->open()->whereKey($pipeline->id)->exists())->toBeTrue();
});

test('confirming the template is recorded once', function () {
    $row = ProposalLocation::factory()->approved()->create(['proposal_id' => grantFor2026()->id]);

    $row->markTemplateConfirmed();
    $first = $row->fresh()->template_confirmed_at;
    $this->travel(2)->days();
    $row->fresh()->markTemplateConfirmed();

    expect($first)->not->toBeNull()
        ->and($row->fresh()->template_confirmed_at?->toDateTimeString())->toBe($first?->toDateTimeString())
        ->and($row->fresh()->state())->toBe(LocationState::Running);
});

test('a pending acceptance keeps the center waiting, whatever else is ready', function () {
    $row = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026()->id]);
    $row->currentAssignment('responsible_employee_id')?->forceFill(['status' => AssignmentStatus::Pending->value])->save();

    expect($row->fresh()->state())->toBe(LocationState::WaitingForResponsible)
        ->and(scopesSay($row, '2026-06-15')['running'])->toBeFalse();
});

test('open() and isOpen() agree on a funded center whose period ran out while it waited for its template', function () {
    $row = ProposalLocation::factory()->approved()->create(['proposal_id' => grantFor2026(['planned_date_end' => '2026-05-31'])->id]);

    expect($row->fresh()->isOpen())->toBeFalse()
        ->and(ProposalLocation::query()->open()->whereKey($row->id)->exists())->toBeFalse();
});

test('open() and isOpen() agree on a pipeline center that was stopped', function () {
    $row = ProposalLocation::factory()->complete()->create([
        'proposal_id' => Proposal::factory()->create()->id,
        'stopped_on' => '2026-03-01',
        'stopped_reason' => 'Never started',
    ]);

    expect($row->fresh()->isOpen())->toBeFalse()
        ->and(ProposalLocation::query()->open()->whereKey($row->id)->exists())->toBeFalse();
});

test('a center whose HR center is inactive reads running but does not run', function () {
    $row = ProposalLocation::factory()->active()->create(['proposal_id' => grantFor2026()->id]);
    $row->centers()->create(['center_id' => insertHrCenter((int) $row->city_id, 'Closed by HR', 'مغلق', isActive: false)]);
    HrCenter::forgetRememberedLookup();

    expect($row->fresh()->state())->toBe(LocationState::Running)
        ->and($row->fresh()->isRunning())->toBeFalse()
        ->and(scopesSay($row, '2026-06-15')['running'])->toBeFalse();
});
