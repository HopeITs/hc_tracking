<?php

use App\Models\Activity;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ScheduleBaseline;

/*
| A center's own history is recorded under `location.*` (spec 2026-12-09):
| the appointment of its responsible (ProposalLocationObserver), their answer
| (Assignment) and a schedule baseline (ScheduleBaseline). A center's birth
| is no event of its own: a row born with a responsible appoints them.
*/

/**
 * The events recorded with the row as subject, oldest first.
 *
 * @return list<string>
 */
function centerEvents(ProposalLocation $row): array
{
    return array_values(Activity::query()
        ->where('subject_type', $row->getMorphClass())
        ->where('subject_id', $row->id)
        ->orderBy('id')
        ->pluck('event')
        ->all());
}

test('a row born with a responsible appoints them as location.owner_changed from nobody, and records no birth', function () {
    $this->actingAs(userWithRole('Public Relations Manager'));
    $row = ProposalLocation::factory()->complete()->create(['proposal_id' => Proposal::factory()->create()->id]);

    $activity = Activity::query()->where('subject_id', $row->id)->where('event', 'location.owner_changed')->sole();

    expect(centerEvents($row))->toBe(['location.owner_changed'])
        ->and($activity->changes)->toEqual(['responsible_employee_id' => [null, $row->responsible_employee_id]]);
});

test('a row born with no responsible records nothing', function () {
    $this->actingAs(userWithRole('Public Relations Manager'));
    $row = ProposalLocation::factory()->create(['proposal_id' => Proposal::factory()->create()->id, 'responsible_employee_id' => null]);

    expect(centerEvents($row))->toBe([]);
});

test('a new responsible, their answer and a baseline are all location events', function () {
    $this->actingAs(userWithRole('General Manager'));
    $row = Activity::withoutRecording(fn (): ProposalLocation => ProposalLocation::factory()->complete()->create(['proposal_id' => Proposal::factory()->create()->id]));
    $previous = $row->responsible_employee_id;
    $employee = insertHrEmployee();

    $row->update(['responsible_employee_id' => $employee]);
    $owner = userWithRole('Managers', $employee);
    $this->actingAs($owner);
    $row->fresh()->currentAssignment('responsible_employee_id')->acknowledge($owner);
    ScheduleBaseline::factory()->create(['proposal_location_id' => $row->id]);

    $changed = Activity::query()->where('subject_id', $row->id)->where('event', 'location.owner_changed')->sole();

    expect(centerEvents($row))->toBe(['location.owner_changed', 'location.assignment_acknowledged', 'location.baseline_saved'])
        ->and($changed->changes)->toEqual(['responsible_employee_id' => [$previous, $employee]]);
});
