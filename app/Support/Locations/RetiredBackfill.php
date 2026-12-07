<?php

declare(strict_types=1);

namespace App\Support\Locations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The Stage B backfills that already-run migrations still name (Y-18, Q4).
 *
 * Y-18 retired the `projects` table and the backfills that read it. The
 * migrations that called them stay as they were merged, so each backfill
 * class survives as a stub that does nothing. That is only right where there
 * is nothing to move: on a fresh database the stubs run while `projects` is
 * still empty. A database restored from before Stage B, with projects in it,
 * stops here instead of silently skipping its backfill; migrate it with the
 * code of the release before Y-18 first.
 */
final class RetiredBackfill
{
    /**
     * Refuse to stand in for a backfill while there are projects to move.
     */
    public static function guard(string $name): void
    {
        if (Schema::hasTable('projects') && DB::table('projects')->exists()) {
            throw new RuntimeException("{$name} was retired by Y-18; this database still has projects. Migrate it with the release before Y-18 first.");
        }
    }
}
