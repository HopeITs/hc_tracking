<?php

use App\Actions\Locations\DeleteCenter;
use App\Actions\Locations\SaveCenter;
use App\Actions\Locations\SaveLocationDetails;
use App\Actions\Proposals\ApproveProposalChange;
use App\Actions\Proposals\RequestProposalChange;
use App\Actions\Proposals\SaveProposal;
use App\Models\Activity;
use App\Models\Media;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalLocation;
use App\Models\Sector;
use App\Models\Task;
use App\Support\ProposalLocationRows;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Validation\ValidationException;

/*
| A center row keeps what it carries: rewriting its HR centers keeps the
| dates of the centers that stay, a row with tasks or files is never
| dropped, a row that carries anything never moves to another city or
| program, and a save is all-or-nothing.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->city = insertHrCity('Aleppo', 'حلب');
    $this->centerA = insertHrCenter($this->city, 'Center A', 'المركز أ');
    $this->centerB = insertHrCenter($this->city, 'Center B', 'المركز ب');
    $this->responsible = insertHrEmployee($this->city);
    $this->program = Program::factory()->create();
    $this->otherProgram = Program::factory()->create();

    $this->financial = userWithRole('Financial');
    $this->actingAs($this->financial);

    $this->draft = Proposal::factory()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
});

function integrityRowOn(Proposal $proposal, array $attributes = []): ProposalLocation
{
    $row = Activity::withoutRecording(fn (): ProposalLocation => ProposalLocation::factory()->create([
        'proposal_id' => $proposal->id,
        'city_id' => test()->city,
        'program_id' => test()->program->id,
        'responsible_employee_id' => test()->responsible,
        'target_beneficiaries' => 100,
        'sort' => 0,
        ...$attributes,
    ]));
    $row->centers()->create(['center_id' => test()->centerA]);

    return $row->fresh();
}

function stopCenterAOf(ProposalLocation $row): void
{
    $row->centers()->where('center_id', test()->centerA)->update([
        'joined_on' => '2026-02-01',
        'stopped_on' => '2026-06-30',
        'stopped_reason' => 'The building was handed back.',
    ]);
}

/**
 * @return array{joined_on: string|null, stopped_on: string|null, stopped_reason: string|null}
 */
function centerADatesOf(ProposalLocation $row): array
{
    $center = $row->fresh()->centers->firstWhere('center_id', test()->centerA);

    return [
        'joined_on' => $center?->joined_on?->toDateString(),
        'stopped_on' => $center?->stopped_on?->toDateString(),
        'stopped_reason' => $center?->stopped_reason,
    ];
}

/**
 * @return array<string, list<string>>
 */
function integrityErrors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('The change was not refused.');
}

function integrityCenterData(Proposal $proposal, array $overrides = []): array
{
    return [
        'proposal_id' => $proposal->id,
        'city_id' => test()->city,
        'program_id' => test()->program->id,
        'city_wide' => false,
        'center_ids' => [test()->centerA],
        'responsible_employee_id' => test()->responsible,
        'is_new' => false,
        'target_beneficiaries' => 100,
        'target_men' => null,
        'target_women' => null,
        'target_boys' => null,
        'target_girls' => null,
        ...$overrides,
    ];
}

$dates = ['joined_on' => '2026-02-01', 'stopped_on' => '2026-06-30', 'stopped_reason' => 'The building was handed back.'];

test('adding a center on the proposal form keeps the dates and reason of the center that stays', function () use ($dates) {
    $row = integrityRowOn($this->draft);
    stopCenterAOf($row);

    app(SaveProposal::class)->handle($this->draft, [...SaveCenter::detailsOf($this->draft), 'locations' => [[
        'city_id' => $this->city,
        'program_id' => $this->program->id,
        'responsible_employee_id' => $this->responsible,
        'center_ids' => [$this->centerA, $this->centerB],
        'city_wide' => false,
        'is_new' => false,
    ]]], $this->financial);

    expect($row->fresh()->centerIds())->toBe([$this->centerA, $this->centerB])
        ->and(centerADatesOf($row))->toBe($dates);
});

test('adding a center through an approved change request keeps the dates and reason of the center that stays', function () use ($dates) {
    $manager = userWithRole('Public Relations Manager');
    $this->actingAs($manager);
    $approved = Proposal::factory()->running()->create();
    $row = integrityRowOn($approved);
    stopCenterAOf($row);

    $request = app(RequestProposalChange::class)->handle($approved, ['locations' => [[
        'city_id' => $this->city,
        'program_id' => $this->program->id,
        'responsible_employee_id' => $this->responsible,
        'center_ids' => [$this->centerA, $this->centerB],
        'city_wide' => false,
        'is_new' => false,
    ]]], 'The donor added a second center here.');
    app(ApproveProposalChange::class)->handle($request);

    expect($row->fresh()->centerIds())->toBe([$this->centerA, $this->centerB])
        ->and(centerADatesOf($row))->toBe($dates);
});

test('a center with tasks or files is not deleted', function (string $carried, string $message) {
    integrityRowOn($this->draft);
    $second = integrityRowOn($this->draft, ['program_id' => $this->otherProgram->id, 'sort' => 1]);

    $carried === 'task'
        ? Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $second->id])
        : Media::factory()->create(['mediable_type' => 'proposal_location', 'mediable_id' => $second->id]);

    $errors = integrityErrors(fn () => app(DeleteCenter::class)->handle($second, $this->financial));

    expect(ProposalLocationRows::rowInUseReason($second))->toBe(__($message))
        ->and(DeleteCenter::canDelete($this->financial, $second))->toBeFalse()
        ->and($errors['center'])->toBe([__($message)])
        ->and(ProposalLocation::query()->whereKey($second->id)->exists())->toBeTrue();
})->with([
    'a task' => ['task', 'centers.crud.in_use_tasks'],
    'a file' => ['file', 'centers.crud.in_use_files'],
]);

test('the in-use messages are written in English and Arabic', function () {
    foreach (['in_use_tasks', 'in_use_files', 'move_refused'] as $key) {
        expect(__('centers.crud.'.$key, [], 'en'))->not->toBe('centers.crud.'.$key)
            ->and(__('centers.crud.'.$key, [], 'ar'))->not->toBe('centers.crud.'.$key)
            ->and(__('centers.crud.'.$key, [], 'ar'))->not->toBe(__('centers.crud.'.$key, [], 'en'));
    }
});

test('a center that carries anything does not move to another program', function (Closure $carry) {
    $row = integrityRowOn($this->draft);
    $carry($row);

    $errors = integrityErrors(fn () => app(SaveCenter::class)->handle($row, integrityCenterData($this->draft, ['program_id' => $this->otherProgram->id]), $this->financial));

    expect($errors['program_id'])->toBe([__('centers.crud.move_refused')])
        ->and(ProposalLocation::query()->whereKey($row->id)->value('program_id'))->toBe($this->program->id);
})->with([
    'sectors' => [fn (ProposalLocation $row) => $row->sectors()->attach(Sector::factory()->create())],
    'a joined date' => [fn (ProposalLocation $row) => $row->forceFill(['joined_on' => '2026-03-01'])->save()],
    'working days' => [fn (ProposalLocation $row) => $row->forceFill(['working_days' => [1, 2, 3]])->save()],
    'an HR center with its own date' => [fn (ProposalLocation $row) => $row->centers()->where('center_id', test()->centerA)->update(['joined_on' => '2026-03-01'])],
    'a task' => [fn (ProposalLocation $row) => Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $row->id])],
]);

test('a split that fails rolls its change request back', function () {
    $approved = Proposal::factory()->running()->create();
    $row = integrityRowOn($approved);
    $chief = userWithRole('General Manager');
    $this->actingAs($chief);

    // The split is written after the request, so the request exists when it fails.
    ProposalLocation::saving(function (): void {
        expect(ProposalChangeRequest::query()->count())->toBe(1);

        throw new RuntimeException('Forced split failure.');
    });

    expect(fn () => app(SaveCenter::class)->handle($row, integrityCenterData($approved, [
        'target_beneficiaries' => 130,
        'target_men' => 50,
        'reason' => 'The donor raised the figure for this center.',
    ]), $chief))->toThrow(RuntimeException::class, 'Forced split failure.');

    expect(ProposalChangeRequest::query()->count())->toBe(0)
        ->and($row->fresh()->target_men)->toBeNull();
});

test('a refused sector leaves the dates, working days and split unsaved', function () {
    $approved = Proposal::factory()->running()->create();
    $row = integrityRowOn($approved);
    $manager = userWithRole('Managers');
    $this->actingAs($manager);
    $inactive = Sector::factory()->inactive()->create();

    $errors = integrityErrors(fn () => app(SaveLocationDetails::class)->handle($row, [
        'workingDays' => [1, 2, 3],
        'targetMen' => 30,
        'sectorIds' => [$inactive->id],
    ], $manager));

    $row->refresh();

    expect($errors['sectorIds'])->toBe([__('sectors.unavailable')])
        ->and($row->working_days)->toBeNull()
        ->and($row->target_men)->toBeNull()
        ->and($row->sectors()->count())->toBe(0);
});
