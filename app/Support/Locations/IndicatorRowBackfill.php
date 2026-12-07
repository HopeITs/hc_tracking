<?php

declare(strict_types=1);

namespace App\Support\Locations;

/**
 * Moved each project indicator onto its location row (Y-15).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill).
 */
final class IndicatorRowBackfill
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
