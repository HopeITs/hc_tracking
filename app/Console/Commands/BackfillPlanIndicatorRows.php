<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Locations\RetiredBackfill;

/**
 * Linked each proposal target to the location row that carried its project (Y-10).
 *
 * Retired by Y-18 (Q4): the migration that ran it stays as merged, so the
 * class stays as a stub with nothing to move (see RetiredBackfill). It is no
 * longer an Artisan command.
 */
final class BackfillPlanIndicatorRows
{
    /**
     * Nothing to plan once `projects` is gone.
     *
     * @return array{link: array<int, array<string, mixed>>, unlinked: list<int>, duplicates: array<int, list<int>>}
     */
    public function plan(): array
    {
        RetiredBackfill::guard(self::class);

        return ['link' => [], 'unlinked' => [], 'duplicates' => []];
    }

    /**
     * @param  array{link: array<int, array<string, mixed>>, unlinked: list<int>, duplicates: array<int, list<int>>}  $plan
     */
    public function apply(array $plan): void {}
}
