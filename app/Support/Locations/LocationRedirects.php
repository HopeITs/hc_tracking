<?php

declare(strict_types=1);

namespace App\Support\Locations;

use App\Models\ProposalLocation;
use Illuminate\Support\Facades\DB;

/**
 * Where an old link to a center lands (spec 2026-12-09 §6.4).
 *
 * `location_redirects` holds every slug a center page was ever reached by —
 * the rows' own slugs from before the project removal and the old projects'
 * slugs and ids that Y-18 carried over — each pointing at a location row.
 * The caller sends the person on to `ProposalLocation::url()`. A slug or id
 * nothing names resolves to nothing, and the caller answers 404.
 */
final class LocationRedirects
{
    /**
     * The row an old `/projects/{slug}` link names, or null.
     */
    public function rowForSlug(string $slug): ?ProposalLocation
    {
        $locationId = DB::table('location_redirects')->where('slug', $slug)->value('proposal_location_id');

        return $locationId === null ? null : ProposalLocation::query()->find((int) $locationId);
    }

    /**
     * The row an old project id (`?project={id}`, a stored link) names, or
     * null.
     */
    public function rowFor(int $legacyProjectId): ?ProposalLocation
    {
        $locationId = DB::table('location_redirects')->where('legacy_project_id', $legacyProjectId)->value('proposal_location_id');

        return $locationId === null ? null : ProposalLocation::query()->find((int) $locationId);
    }

    /**
     * The rows several old project ids name, keyed by the old id; an id with
     * no redirect is left out. Two queries, whatever the count.
     *
     * @param  list<int>  $legacyProjectIds
     * @return array<int, ProposalLocation>
     */
    public function rowForMany(array $legacyProjectIds): array
    {
        if ($legacyProjectIds === []) {
            return [];
        }

        $map = DB::table('location_redirects')->whereIn('legacy_project_id', $legacyProjectIds)->pluck('proposal_location_id', 'legacy_project_id');
        $rows = ProposalLocation::query()->whereKey($map->values()->all())->get()->keyBy('id');
        $result = [];

        foreach ($map as $projectId => $locationId) {
            $row = $rows->get((int) $locationId);

            if ($row !== null) {
                $result[(int) $projectId] = $row;
            }
        }

        return $result;
    }
}
