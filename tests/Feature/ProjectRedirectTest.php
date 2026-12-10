<?php

declare(strict_types=1);

use App\Models\ProposalLocation;
use App\Support\Locations\LocationRedirects;
use App\Support\Reporting\PlaceBridge;
use Illuminate\Support\Facades\DB;

/**
 * Old links to a center page keep working after the project removal (spec
 * 2026-12-09 §6.4): `location_redirects` names every slug a center page was
 * ever reached by, and an old project's id; `/projects/{slug}` answers with a
 * 301 to the center's card on its proposal, an unknown slug with a 404.
 */
function redirectTo(ProposalLocation $row, string $slug, ?int $projectId = null): void
{
    DB::table('location_redirects')->insert([
        'slug' => $slug, 'legacy_project_id' => $projectId, 'proposal_location_id' => $row->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    $this->actingAs(userWithRole('General Manager'));
});

test('an old center link redirects permanently to the center card on its proposal', function () {
    $row = placeRow();
    redirectTo($row, 'hc-2026-101-aleppo-education');

    $this->get('/projects/hc-2026-101-aleppo-education')
        ->assertStatus(301)
        ->assertRedirect($row->url());

    expect($row->url())->toEndWith('#center-'.$row->id)
        ->and($row->url())->toContain('/proposals/');
});

test('an old project slug redirects to the center that succeeded it', function () {
    $row = placeRow();
    redirectTo($row, 'aleppo-wells', 7);

    $this->get('/projects/aleppo-wells')
        ->assertStatus(301)
        ->assertRedirect($row->url());
});

test('an unknown slug is not found', function () {
    $this->get('/projects/no-such-place')->assertNotFound();
});

test('an old file link redirects to the file on the proposal', function () {
    $row = placeRow();
    redirectTo($row, 'homs-shelter');

    $this->get('/projects/homs-shelter/files/42/download')
        ->assertStatus(301)
        ->assertRedirect(route('proposals.files.download', [$row->proposal, 42]));
});

test('the old project routes are gone', function () {
    expect(Route::has('projects.index'))->toBeFalse()
        ->and(Route::has('projects.show'))->toBeFalse()
        ->and(Route::has('projects.files.download'))->toBeFalse();
});

test('an old project id is answered by its row, one by one or many at once', function () {
    $row = placeRow();
    redirectTo($row, 'idlib-school', 9);

    expect(app(LocationRedirects::class)->rowFor(9)?->id)->toBe($row->id)
        ->and(app(LocationRedirects::class)->rowFor(10))->toBeNull()
        ->and(array_map(fn (ProposalLocation $found): int => $found->id, app(LocationRedirects::class)->rowForMany([9, 10])))->toBe([9 => $row->id]);
});

test('an old matrix link to a project opens the place of its row', function () {
    $row = placeRow();
    redirectTo($row, 'raqqa-clinic', 11);

    $place = app(PlaceBridge::class)->placeOfLegacyProject(11);

    expect($place?->cityId)->toBe($row->city_id)
        ->and($place?->programId)->toBe((int) $row->program_id)
        ->and($place?->centerId)->toBe($row->centerIds()[0] ?? null)
        ->and(app(PlaceBridge::class)->placeOfLegacyProject(12))->toBeNull();
});
