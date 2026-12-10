<?php

use App\Models\Proposal;
use App\Models\User;
use Livewire\Livewire;

test('a project running past the grant term is flagged', function () {
    $user = User::factory()->create();
    $proposal = Proposal::factory()->create([
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
    ]);

    placeRowFrom([
        'name' => 'Overrunning Water Network',
        'start_date' => '2026-02-01',
        'end_date' => '2027-06-30',
    ], proposal: $proposal);

    Livewire::actingAs($user)
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->set('tab', 'projects')
        // Stage 3b: the Projects & places section flags it with an "Ends after grant" pill.
        ->assertSee(__('proposals.sections.ends_after_grant'))
        ->assertSeeHtml('data-outruns-grant');
})->skip('Removed with the project page (spec 2026-12-09): a center follows its proposal\'s dates and cannot run past the grant');

test('a center ending inside the grant term shows as a card, not flagged', function () {
    $user = User::factory()->create();
    $proposal = Proposal::factory()->create([
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
    ]);

    $row = placeRowFrom([
        'name' => 'Contained Mobile Clinic',
        'start_date' => '2026-02-01',
        'end_date' => '2026-11-30',
    ], proposal: $proposal);

    Livewire::actingAs($user)
        ->test('pages::proposals.show', ['proposal' => $proposal])
        ->set('tab', 'projects')
        // Spec 2026-12-09: the old Projects tab is the Centers section now.
        ->assertSeeHtml('id="center-'.$row->id.'"')
        ->assertDontSeeHtml('data-outruns-grant');
});
