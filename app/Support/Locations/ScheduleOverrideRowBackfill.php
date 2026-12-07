<?php

declare(strict_types=1);

namespace App\Support\Locations;

/**
 * Moved each activity schedule override onto its location row (Y-14).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill).
 */
final class ScheduleOverrideRowBackfill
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
