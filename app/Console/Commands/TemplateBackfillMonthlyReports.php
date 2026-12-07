<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Locations\RetiredBackfill;

/**
 * Pointed each monthly report at its project's template (Y-02).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill). It is no
 * longer an Artisan command.
 */
final class TemplateBackfillMonthlyReports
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
     * @return list<int>
     */
    public function unmappedIds(array $plan): array
    {
        return [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $plan
     */
    public function apply(array $plan): int
    {
        return 0;
    }
}
