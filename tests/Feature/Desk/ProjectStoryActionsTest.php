<?php

use App\Enums\MonthlyReportStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Proposal;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-09-15 09:00:00');

    $this->project = placeRowFrom([], 'active', Proposal::factory()->create(['status' => ProposalStatus::Active, 'name' => 'Clean Water Phase One']));
});

test('a manager sees the edit and archive actions on the Story', function () {
    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertSeeHtml('data-test="edit-project"')
        ->assertSeeHtml('data-test="archive-project"')
        ->assertDontSeeHtml('data-test="edit-project-locked"');
});

test('a viewer without the permissions sees no edit or archive actions at all', function () {
    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertDontSeeHtml('data-test="edit-project')
        ->assertDontSeeHtml('data-test="archive-project')
        ->assertDontSeeHtml('wire:click="openEditModal(')
        ->assertDontSeeHtml('wire:click="confirmArchive(');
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
    expect($row->fresh()->status)->toBe(ProjectStatus::Archived);
});

test('a viewer without the archive permission sees no Restore on an archived project', function () {
    $this->project->forceFill(['status' => ProjectStatus::Archived])->saveQuietly();

    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertDontSeeHtml('data-test="restore-project');
});

test('archiving is refused for a viewer without the permission', function () {
    $row = $this->project;

    Livewire::actingAs(userWithRole('Team Member'))
        ->test('pages::projects.show', ['project' => $row->slug])
        ->call('confirmArchive', $row->id)
        ->assertForbidden();

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active);
});

test('the months strip shows a validated month', function () {
    // The report must sit at the row's place for the Story to read it (Y-16).
    Activity::withoutRecording(fn () => reportAtRow($this->project, ['status' => MonthlyReportStatus::Validated, 'period' => '2026-08-01']));

    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertSeeHtml('data-test="story-months"')
        ->assertSeeHtml('data-month-state="validated"');
});

test('the side column still shows the funding history entry', function () {
    Livewire::actingAs(userWithRole('General Manager'))
        ->test('pages::projects.show', ['project' => $this->project->slug])
        ->assertSeeHtml('data-test="funding-history"')
        ->assertSee('Clean Water Phase One');
});
