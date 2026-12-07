<?php

declare(strict_types=1);

namespace App\Support\Locations;

/**
 * Moved each risk from its project onto the project's location row (Y-13).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill).
 */
final class RiskRowBackfill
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
