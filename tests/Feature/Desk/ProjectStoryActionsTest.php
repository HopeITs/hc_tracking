<?php

use App\Enums\MonthlyReportStatus;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Proposal;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-09-15 09:00:00');

    $this->project = placeRowFrom([], 'active', Proposal::factory()->create(['status' => ProposalStatus::Active, 'name' => 'Clean Water Phase One']));
});

/*
| 2026-12-09: the Story's edit and archive became the Edit and Stop of the
| center's card in its proposal's Centers section.
*/

test('a manager sees the edit and stop actions on the center card', function () {
    $centerId = $this->project->centerIds()[0];

    Livewire::actingAs(userWithRole('General Manager'))->withQueryParams(['ptab' => 'projects'])
        ->test('pages::proposals.show', ['proposal' => $this->project->proposal])
        ->assertSeeHtml('data-test="edit-center-'.$this->project->id.'"')
        ->assertSeeHtml('data-test="stop-center-'.$this->project->id.'-'.$centerId.'"');
});

test('a viewer without the permissions sees no edit or stop actions at all', function () {
    Livewire::actingAs(userWithRole('Team Member'))->withQueryParams(['ptab' => 'projects'])
        ->test('pages::proposals.show', ['proposal' => $this->project->proposal])
        ->assertSeeHtml('id="center-'.$this->project->id.'"')
        ->assertDontSeeHtml('data-test="edit-center-')
        ->assertDontSeeHtml('data-test="stop-center-')
        ->assertDontSeeHtml('wire:click="openCenterEdit(')
        ->assertDontSeeHtml('wire:click="openCenterStop(');
});

test('archiving from the Story archives the place and offers Restore', function () {
    $row = $this->project;

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $row->slug])
        ->call('confirmArchive', $row->id)
        ->assertSet('showArchiveModal', true)
        ->call('archiveProject')
        ->assertSet('showArchiveModal', false)
        ->assertSeeHtml('data-test="restore-project"')
        ->assertDontSeeHtml('data-test="archive-project"');

    // Y-17: it is the row that carries the status.
    expect($row->fresh()->status)->toBe('archived');
})->skip('Removed with the project page (spec 2026-12-09): a center is no longer archived or restored; stopping it is covered by CentersSectionTest');

test('a viewer without the archive permission sees no Restore on an archived project', function () {
    $this->project->forceFill(['status' => 'archived'])->saveQuietly();

    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertDontSeeHtml('data-test="restore-project');
})->skip('Removed with the project page (spec 2026-12-09): a center has no archived state and no Restore');

test('stopping is refused for a viewer without the permission', function () {
    $row = $this->project;

    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::proposals.show', ['proposal' => $row->proposal])
        ->call('openCenterStop', $row->id, $row->centerIds()[0])
        ->assertForbidden();

    expect($row->fresh()->centers->every(fn ($center): bool => $center->stopped_on === null))->toBeTrue();
});

test('the months strip shows a validated month', function () {
    // The report must sit at the row's place for the Story to read it (Y-16).
    Activity::withoutRecording(fn () => reportAtRow($this->project, ['status' => MonthlyReportStatus::Validated, 'period' => '2026-08-01']));

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertSeeHtml('data-test="story-months"')
        ->assertSeeHtml('data-month-state="validated"');
})->skip('Removed with the project page (spec 2026-12-09): the Story and its months strip are gone');

test('the side column still shows the funding history entry', function () {
    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertSeeHtml('data-test="funding-history"')
        ->assertSee('Clean Water Phase One');
})->skip('Removed with the project page (spec 2026-12-09): the Story and its side column are gone');
