<?php

declare(strict_types=1);

namespace App\Support\Locations;

/**
 * Moved the plan update tables onto their location rows (Y-14).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill).
 */
final class PlanUpdateRowBackfill
{
    /**
     * Nothing to move once `projects` is gone.
     *
     * @return array<string, mixed>
     */
    public function run(bool $apply = false): array
    {
        RetiredBackfill::guard(self::class);

        return [];
    }
}
