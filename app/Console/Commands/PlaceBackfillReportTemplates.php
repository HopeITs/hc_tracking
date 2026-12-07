<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Locations\RetiredBackfill;

/**
 * Gave each report template its place from its project (Y-01).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill). It is no
 * longer an Artisan command.
 */
final class PlaceBackfillReportTemplates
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
