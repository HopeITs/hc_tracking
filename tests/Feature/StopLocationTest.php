<?php

use App\Actions\Locations\SaveLocationDetails;
use App\Actions\Locations\StopLocation;
use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Events\LocationPeriodChanged;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-06-15');
    $this->proposal = Proposal::factory()->running()->create([
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
    ]);
    $this->actingAs(User::factory()->role('Managers')->create());
});

/**
 * A running center of the test proposal: field work when $hrCenters is 0.
 *
 * @param  array<string, mixed>  $attributes
 */
function stoppableCenter(int $hrCenters = 0, array $attributes = []): ProposalLocation
{
    $factory = ProposalLocation::factory()->active();
    $factory = $hrCenters > 0 ? $factory->withCenters($hrCenters) : $factory->cityWide();

    return $factory->create(['proposal_id' => test()->proposal->id, ...$attributes])->fresh();
}

function stopCenter(ProposalLocation $row, ?int $centerId, ?string $on, ?string $reason = 'Closed by HR'): void
{
    app(StopLocation::class)->handle($row, $centerId, $on === null ? null : CarbonImmutable::parse($on), $reason);
}

test('a center with no HR center stops on the row, with its reason, and says so once', function () {
    $row = stoppableCenter();

    stopCenter($row, null, '2026-06-01');

    $row->refresh();

    expect($row->stopped_on->toDateString())->toBe('2026-06-01')
        ->and($row->stopped_reason)->toBe('Closed by HR')
        ->and($row->state())->toBe(LocationState::Stopped);

    $activity = Activity::query()->where('subject_type', 'proposal_location')->where('subject_id', $row->id)->where('event', 'location.stopped')->sole();

    expect($activity->properties['center_id'])->toBeNull()
        ->and($activity->properties)->not->toHaveKey('reason')
        ->and(json_encode($activity->properties))->not->toContain('Closed by HR');
});

test('stopping one HR center of two keeps the row running', function () {
    $row = stoppableCenter(2);
    [$first, $second] = $row->centerIds();

    stopCenter($row, $first, '2026-06-01');

    $row = $row->fresh();

    expect($row->centers()->where('center_id', $first)->value('stopped_reason'))->toBe('Closed by HR')
        ->and($row->centers()->where('center_id', $second)->value('stopped_on'))->toBeNull()
        ->and($row->stopped_on)->toBeNull()
        ->and($row->state())->toBe(LocationState::Running)
        ->and(ProposalLocation::query()->running()->whereKey($row->id)->exists())->toBeTrue()
        ->and(Activity::query()->where('event', 'location.stopped')->value('properties')['center_id'])->toBe($first);

    stopCenter($row, $second, '2026-06-10');

    expect($row->fresh()->state())->toBe(LocationState::Stopped);
});

test('clearing the date runs the center again', function () {
    $row = stoppableCenter(1);
    $centerId = $row->centerIds()[0];
    stopCenter($row, $centerId, '2026-06-01');

    stopCenter($row, $centerId, null, null);

    expect($row->centers()->where('center_id', $centerId)->first(['stopped_on', 'stopped_reason'])->only(['stopped_on', 'stopped_reason']))->toBe(['stopped_on' => null, 'stopped_reason' => null])
        ->and($row->fresh()->state())->toBe(LocationState::Running)
        ->and(Activity::query()->where('event', 'location.restarted')->count())->toBe(1);

    stopCenter($row, $centerId, null, null);

    expect(Activity::query()->where('event', 'location.restarted')->count())->toBe(1);
});

test('stopping needs a reason', function (?string $reason) {
    $row = stoppableCenter();

    expect(fn () => stopCenter($row, null, '2026-06-01', $reason))
        ->toThrow(ValidationException::class, __('centers.stop.reason_required'));

    expect($row->fresh()->stopped_on)->toBeNull();
})->with([
    'none' => [null],
    'blank' => ['   '],
]);

test('a center cannot stop before it started', function () {
    $row = stoppableCenter(1);
    $centerId = $row->centerIds()[0];
    $row->centers()->where('center_id', $centerId)->update(['joined_on' => '2026-03-01']);

    expect(fn () => stopCenter($row->fresh(), $centerId, '2026-02-28'))
        ->toThrow(ValidationException::class);

    stopCenter($row->fresh(), $centerId, '2026-03-01');

    expect($row->centers()->where('center_id', $centerId)->value('stopped_on')?->toDateString())->toBe('2026-03-01');
});

test('a row with HR centers stops through them, never on the row', function () {
    $row = stoppableCenter(1);

    expect(fn () => stopCenter($row, null, '2026-06-01'))
        ->toThrow(ValidationException::class, __('centers.stop.through_centers'));
});

test('an HR center that is not on the row is refused', function () {
    $row = stoppableCenter(1);
    $elsewhere = stoppableCenter(1);

    expect(fn () => stopCenter($row, $elsewhere->centerIds()[0], '2026-06-01'))
        ->toThrow(ValidationException::class, __('centers.stop.unknown_center'));

    expect($elsewhere->centers()->value('stopped_on'))->toBeNull();
});

test('a center stops only on a proposal the donor approved', function () {
    $row = stoppableCenter();
    $this->proposal->forceFill(['status' => ProposalStatus::Submitted])->save();

    expect(fn () => stopCenter($row->fresh(), null, '2026-06-01'))
        ->toThrow(ValidationException::class, __('centers.stop.not_funded'));

    expect($row->fresh()->stopped_on)->toBeNull();

    Livewire::test('pages::proposals.show', ['proposal' => $this->proposal])
        ->call('openCenterStop', $row->id)
        ->assertForbidden();
});

test('center managers and the program manager may stop, the responsible and a team member may not', function () {
    $managerEmployee = insertHrEmployee();
    $responsibleEmployee = insertHrEmployee();
    $row = stoppableCenter(attributes: [
        'program_id' => Program::factory()->create(['manager_id' => $managerEmployee])->id,
        'responsible_employee_id' => $responsibleEmployee,
    ]);

    $this->actingAs(userWithRole('Team Member', $responsibleEmployee));
    expect(fn () => stopCenter($row, null, '2026-06-01'))->toThrow(AuthorizationException::class);

    $this->actingAs(User::factory()->role('Team Member')->create());
    expect(fn () => stopCenter($row, null, '2026-06-01'))->toThrow(AuthorizationException::class);

    expect($row->fresh()->stopped_on)->toBeNull();

    $this->actingAs(userWithRole('Team Member', $managerEmployee));
    stopCenter($row, null, '2026-06-01');

    expect($row->fresh()->stopped_on->toDateString())->toBe('2026-06-01');
});

test('a team member gets a 403 from the proposal page', function () {
    $row = stoppableCenter();

    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('pages::proposals.show', ['proposal' => $this->proposal])
        ->call('openCenterStop', $row->id)
        ->assertForbidden();
});

test('a center of another proposal is never reached from this proposal\'s page', function () {
    $stranger = ProposalLocation::factory()->active()->cityWide()->create();

    Livewire::actingAs(User::factory()->role('Managers')->create())
        ->test('pages::proposals.show', ['proposal' => $this->proposal])
        ->call('openCenterStop', $stranger->id)
        ->assertNotFound();

    expect($stranger->fresh()->stopped_on)->toBeNull();
});

test('running a center again or stopping it later tells the monthly reports, stopping it earlier does not', function () {
    Event::fake([LocationPeriodChanged::class]);
    $row = stoppableCenter(1);
    $centerId = $row->centerIds()[0];

    stopCenter($row, $centerId, '2026-06-01');
    Event::assertNotDispatched(LocationPeriodChanged::class);

    stopCenter($row, $centerId, '2026-08-01');
    Event::assertDispatched(LocationPeriodChanged::class, fn (LocationPeriodChanged $event): bool => $event->row->is($row)
        && $event->oldEnd->toDateString() === '2026-06-01'
        && $event->newEnd->toDateString() === '2026-08-01');

    stopCenter($row, $centerId, null, null);
    Event::assertDispatchedTimes(LocationPeriodChanged::class, 2);
});

test('an earlier joined date tells the monthly reports', function () {
    Event::fake([LocationPeriodChanged::class]);
    $row = stoppableCenter(attributes: ['joined_on' => '2026-03-01']);

    app(SaveLocationDetails::class)->handle($row, ['joinedOn' => '2026-04-01'], auth()->user());
    Event::assertNotDispatched(LocationPeriodChanged::class);

    app(SaveLocationDetails::class)->handle($row->fresh(), ['joinedOn' => '2026-02-01'], auth()->user());
    Event::assertDispatched(LocationPeriodChanged::class, fn (LocationPeriodChanged $event): bool => $event->newStart->toDateString() === '2026-02-01');
});

test('one HR center joining earlier tells the monthly reports while another keeps the row starting with its proposal', function () {
    Event::fake([LocationPeriodChanged::class]);
    $row = stoppableCenter(2);
    [$early, $withoutDate] = $row->centerIds();
    $row->centers()->where('center_id', $early)->update(['joined_on' => '2026-05-01']);

    app(SaveLocationDetails::class)->handle($row->fresh(), ['centerJoinedOn' => [(string) $early => '2026-02-01']], auth()->user());

    expect($row->fresh()->periodStart()->toDateString())->toBe('2026-01-01')
        ->and($row->fresh()->periodForCenter($withoutDate)[0]->toDateString())->toBe('2026-01-01');
    Event::assertDispatched(LocationPeriodChanged::class, fn (LocationPeriodChanged $event): bool => $event->row->is($row)
        && $event->oldStart->toDateString() === '2026-05-01'
        && $event->newStart->toDateString() === '2026-02-01');
});
