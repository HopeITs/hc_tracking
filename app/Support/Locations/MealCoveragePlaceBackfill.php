<?php

declare(strict_types=1);

namespace App\Support\Locations;

/**
 * Turned each project MEAL coverage into a place coverage (Y-12).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill).
 */
final class MealCoveragePlaceBackfill
{
    /**
     * Nothing to move once `projects` is gone.
     *
     * @return array{conflicts: array<string, list<int>>}
     */
    public function run(bool $apply = false): array
    {
        RetiredBackfill::guard(self::class);

        return ['conflicts' => []];
    }
}
