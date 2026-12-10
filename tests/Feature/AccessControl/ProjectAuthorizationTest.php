<?php

use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Project removal (2026-12-09): a center is edited and stopped from the card
| of its proposal's Centers section. Edit is for proposals.manage-centers,
| the center's responsible and its program's manager; Stop is for
| proposals.manage-centers and the program's manager, never the responsible.
| Adding a file to a center is gone (decision 8), so the file half of these
| cases went with it.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->ownerEmployee = insertHrEmployee();
    $this->owner = userWithRole('Team Member', $this->ownerEmployee);
    $this->row = placeRowFrom(['user_id' => $this->ownerEmployee]);
    $this->centers = fn (User $user) => Livewire::actingAs($user)->test('pages::proposals.show', ['proposal' => $this->row->proposal]);
    $this->rowId = $this->row->id;
    $this->centerId = $this->row->centerIds()[0];
    $this->stopOn = $this->row->proposal->periodStart()->toDateString();
});

test('a Team Member cannot edit someone else\'s center', function () {
    ($this->centers)(userWithRole('Team Member'))->call('openCenterEdit', $this->rowId)->assertForbidden();
});

test('the owner edits their center, but cannot stop it', function () {
    ($this->centers)($this->owner)->call('openCenterEdit', $this->rowId)->assertOk()->assertSet('showCenterEdit', true);

    ($this->centers)($this->owner)->call('openCenterStop', $this->rowId, $this->centerId)->assertForbidden();
});

test('an owner\'s edit offers no program or owner field, so it cannot move the place', function () {
    // Y-17: the place, its program and its responsible come from the proposal
    // (D-93), so the delivery form has no field for any of them — the owner
    // edits what delivery owns and nothing else.
    $page = ($this->centers)($this->owner)
        ->call('openCenterEdit', $this->rowId)
        ->assertDontSeeHtml('wire:model="programId"')
        ->assertDontSeeHtml('wire:model="userId"')
        ->assertDontSeeHtml('wire:model="name"')
        ->set('workingDays', ['1', '2', '3'])
        ->call('saveCenterEdit')
        ->assertHasNoErrors();

    expect(property_exists($page->instance(), 'programId'))->toBeFalse()
        ->and(property_exists($page->instance(), 'userId'))->toBeFalse();

    expect($this->row->fresh())
        ->working_days->toBe([1, 2, 3])
        ->program_id->toBe($this->row->program_id)
        ->responsible_employee_id->toBe($this->ownerEmployee);
});

test('an owner cannot stop a center', function () {
    ($this->centers)($this->owner)
        ->call('openCenterStop', $this->rowId, $this->centerId)
        ->assertForbidden();

    expect($this->row->centers()->where('center_id', $this->centerId)->value('stopped_on'))->toBeNull();
});

test('a program manager edits any center in their program', function () {
    $managerEmployee = insertHrEmployee();
    $programManager = userWithRole('Team Member', $managerEmployee);
    Program::query()->whereKey($this->row->program_id)->update(['manager_id' => $managerEmployee]);

    ($this->centers)($programManager)->call('openCenterEdit', $this->rowId)->assertOk()->assertSet('showCenterEdit', true);
});

test('managers stop a center and run it again', function () {
    $manager = userWithRole('Managers');

    ($this->centers)($manager)
        ->call('openCenterStop', $this->rowId, $this->centerId)
        ->set('stopOn', $this->stopOn)
        ->set('stopReason', 'Closed by HR')
        ->call('saveCenterStop')
        ->assertHasNoErrors();

    expect($this->row->centers()->where('center_id', $this->centerId)->value('stopped_on'))->not->toBeNull();

    ($this->centers)($manager)
        ->call('openCenterRestart', $this->rowId, $this->centerId)
        ->call('saveCenterStop')
        ->assertHasNoErrors();

    expect($this->row->centers()->where('center_id', $this->centerId)->value('stopped_on'))->toBeNull();
});
