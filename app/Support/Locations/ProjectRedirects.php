<?php

declare(strict_types=1);

namespace App\Support\Locations;

use App\Models\ProposalLocation;
use Illuminate\Support\Facades\DB;

/**
 * Old project ids, read through the frozen `project_redirects` table (Y-18,
 * contracts §7): each project that a location row carried maps to the row of
 * its most recent proposal (D-94), written once when `projects` was retired.
 *
 * Old links (`?project=`, `?center=` and the like) and anything else that
 * still holds a project id ask here; nothing reads a `projects` table any
 * more.
 */
final class ProjectRedirects
{
    /**
     * The row an old project id became, or null when no redirect names it.
     */
    public function rowFor(int $projectId): ?ProposalLocation
    {
        $locationId = DB::table('project_redirects')->where('project_id', $projectId)->value('proposal_location_id');

        return $locationId === null ? null : ProposalLocation::query()->find((int) $locationId);
    }

    /**
     * The rows of many old project ids, in two queries.
     *
     * @param  list<int>  $projectIds
     * @return array<int, ProposalLocation> project id => its row
     */
    public function rowForMany(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $map = DB::table('project_redirects')->whereIn('project_id', $projectIds)->pluck('proposal_location_id', 'project_id');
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
