<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Models\Proposal;
use App\Models\ReportTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Quarter-end narrative questions are asked per proposal, every three
 * months from that proposal's own start month (MEAL Manager Q14, Q22).
 */
final class QuarterEnds
{
    /**
     * The first day of the month the proposal starts: the actual begin,
     * or the planned one before it is known.
     */
    public static function startOf(Proposal $proposal): CarbonImmutable
    {
        $begin = $proposal->actual_date_begin ?? $proposal->planned_date_begin;

        return CarbonImmutable::parse($begin->toDateString())->startOfMonth();
    }

    /**
     * Whether the proposal's quarter ends in the month of the given day:
     * the third, sixth, ... month counted from its start month.
     */
    public static function endsIn(Proposal $proposal, CarbonImmutable $month): bool
    {
        $start = self::startOf($proposal);
        $monthsSinceStart = ($month->year - $start->year) * 12 + ($month->month - $start->month);

        return $monthsSinceStart >= 0 && $monthsSinceStart % 3 === 2;
    }

    /**
     * The template's proposals whose quarter ends in the month, by id.
     *
     * @return Collection<int, Proposal>
     */
    public static function proposalsEndingIn(ReportTemplate $template, CarbonImmutable $month): Collection
    {
        return $template->proposals()
            ->orderBy('proposals.id')
            ->get()
            ->filter(fn (Proposal $proposal): bool => self::endsIn($proposal, $month))
            ->values();
    }
}
