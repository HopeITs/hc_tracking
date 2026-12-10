<?php

declare(strict_types=1);

namespace App\Support\Locations;

use App\Events\LocationPeriodChanged;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use Carbon\CarbonImmutable;

/**
 * Tells the monthly reports when a center's period grew: an earlier joined
 * date (SaveLocationDetails), a stop cleared or moved later (StopLocation).
 * Each HR center of the row is compared on its own window
 * (ProposalLocation::periodForCenter()), so one center starting earlier
 * counts even while another keeps the row's overall start where it was.
 * Only a center MEAL confirmed a template for has reports to generate. The
 * event is dispatched after the surrounding transaction commits.
 */
final class LocationPeriodGrowth
{
    /**
     * The key of the row's own window, for a row without HR centers.
     */
    private const string RowKey = 'row';

    /**
     * The window of every HR center of the row as it stands now (or of the
     * row itself when it has none), read fresh from the database.
     *
     * @return array<int|string, array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>
     */
    public static function of(ProposalLocation $row): array
    {
        return self::windows(self::fresh($row));
    }

    /**
     * Raise LocationPeriodChanged when any window now starts earlier or ends
     * later than it did in $before. The event carries the first window that
     * grew.
     *
     * @param  array<int|string, array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>  $before
     */
    public static function announce(ProposalLocation $row, array $before): void
    {
        $fresh = self::fresh($row);

        if ($fresh->template_confirmed_at === null) {
            return;
        }

        foreach (self::windows($fresh) as $key => [$newStart, $newEnd]) {
            [$oldStart, $oldEnd] = $before[$key] ?? [null, null];

            if ($oldStart === null || $oldEnd === null || $newStart === null || $newEnd === null) {
                continue;
            }

            if ($newStart->lt($oldStart) || $newEnd->gt($oldEnd)) {
                LocationPeriodChanged::dispatch($fresh, $oldStart, $oldEnd, $newStart, $newEnd);

                return;
            }
        }
    }

    /**
     * @return array<int|string, array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>
     */
    private static function windows(ProposalLocation $row): array
    {
        if ($row->centers->isEmpty()) {
            return [self::RowKey => $row->periodForCenter(null)];
        }

        return $row->centers
            ->mapWithKeys(fn (ProposalLocationCenter $center): array => [$center->center_id => $row->periodForCenter($center->center_id)])
            ->all();
    }

    private static function fresh(ProposalLocation $row): ProposalLocation
    {
        return ProposalLocation::query()->with(['proposal', 'centers'])->findOrFail($row->getKey());
    }
}
