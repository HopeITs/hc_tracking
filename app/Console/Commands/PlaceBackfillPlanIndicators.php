<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Locations\RetiredBackfill;

/**
 * Gave each target its place from its project (Y-08).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill). It is no
 * longer an Artisan command.
 */
final class PlaceBackfillPlanIndicators
{
    /**
     * Nothing to plan once `projects` is gone.
     *
     * @return array<int, array<string, mixed>>
     */
    public function plan(): array
    {
        RetiredBackfill::guard(self::class);

        return [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $plan
     */
    public function apply(array $plan): void {}
}
