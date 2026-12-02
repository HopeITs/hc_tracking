<?php

declare(strict_types=1);

namespace App\Support\Locations;

use App\Models\ProposalLocation;
use Illuminate\Support\Facades\DB;

/**
 * Resolve the slug in a `projects/{project}` URL to the location row the
 * Projects screen shows (Y-16, D-93).
 *
 * The URL segment keeps its name: it is internal, and five call sites pass it
 * as `['project' => …]`. What changed is what it resolves to.
 *
 * Two answers, in order:
 *
 * 1. a **location row** with that slug — the links of today;
 * 2. an old project slug frozen in `project_redirects` (Y-18, contracts §7),
 *    answered by the row of that project's most recent proposal, so every
 *    saved link keeps working once `projects` is gone. The caller redirects
 *    (301) to the row's own URL.
 *
 * A slug that is neither resolves to nothing and the caller 404s.
 */
final class LocationFromSlug
{
    /**
     * The row whose own slug this is, or null.
     */
    public function row(string $slug): ?ProposalLocation
    {
        return ProposalLocation::query()->where('slug', $slug)->first();
    }

    /**
     * The row an old project slug redirects to, or null when no redirect
     * names it.
     */
    public function successorOfProjectSlug(string $slug): ?ProposalLocation
    {
        $locationId = DB::table('project_redirects')->where('slug', $slug)->value('proposal_location_id');

        return $locationId === null ? null : ProposalLocation::query()->find((int) $locationId);
    }
}
