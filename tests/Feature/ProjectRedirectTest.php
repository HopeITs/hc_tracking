<?php

declare(strict_types=1);

use App\Models\ProposalLocation;
use App\Support\Locations\ProjectRedirects;
use App\Support\Reporting\PlaceBridge;
use Illuminate\Support\Facades\DB;

/**
 * Y-18 slice 3 (contracts §7 `project_redirects`): an old `projects/{slug}`
 * link keeps working once `projects` is gone. The table is filled once, by its
 * migration (DropProjectsTablesTest), from the row of each project's most
 * recent proposal (D-94); a slug that matches no row is looked up there and
 * answered with a 301, and an old project id is answered with its row.
 */
function redirectTo(ProposalLocation $row, string $slug, int $projectId): void
{
    DB::table('project_redirects')->insert([
        'slug' => $slug, 'project_id' => $projectId, 'proposal_location_id' => $row->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    $this->actingAs(userWithRole('General Manager'));
});

test('an old project slug redirects permanently to its row', function () {
    $row = placeRow();
    redirectTo($row, 'aleppo-wells', 7);

    $this->get('/projects/aleppo-wells')
        ->assertStatus(301)
        ->assertRedirect(route('projects.show', $row));
});

test('the redirect keeps the query string', function () {
    $row = placeRow();
    redirectTo($row, 'homs-shelter', 8);

    $this->get('/projects/homs-shelter?tab=targets')
        ->assertStatus(301)
        ->assertRedirect(route('projects.show', [$row, 'tab' => 'targets']));
});

test('an unknown slug is not found', function () {
    $this->get('/projects/no-such-place')->assertNotFound();
});

test('a row\'s own slug is served directly', function () {
    $row = placeRow();

    $this->get(route('projects.show', $row))->assertOk();
});

test('an old project id is answered by its row, one by one or many at once', function () {
    $row = placeRow();
    redirectTo($row, 'idlib-school', 9);

    expect(app(ProjectRedirects::class)->rowFor(9)?->id)->toBe($row->id)
        ->and(app(ProjectRedirects::class)->rowFor(10))->toBeNull()
        ->and(array_map(fn (ProposalLocation $found): int => $found->id, app(ProjectRedirects::class)->rowForMany([9, 10])))->toBe([9 => $row->id]);
});

test('an old matrix link to a project opens the place of its row', function () {
    $row = placeRow();
    redirectTo($row, 'raqqa-clinic', 11);

    $place = app(PlaceBridge::class)->placeOfProject(11);

    expect($place?->cityId)->toBe($row->city_id)
        ->and($place?->programId)->toBe((int) $row->program_id)
        ->and($place?->centerId)->toBe($row->centerIds()[0] ?? null)
        ->and(app(PlaceBridge::class)->placeOfProject(12))->toBeNull();
});
