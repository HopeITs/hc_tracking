<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Models\Proposal;
use App\Models\ReportTemplate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
     * The first day of the proposal's last month: the extended end, else the
     * actual end, else the planned end (the end MonthlyReportGenerator::
     * windowOf() reports to); null for a proposal not saved with an end yet.
     */
    public static function lastMonthOf(Proposal $proposal): ?CarbonImmutable
    {
        $end = $proposal->extended_date_end ?? $proposal->actual_date_end ?? $proposal->getAttribute('planned_date_end');

        return $end instanceof CarbonInterface ? CarbonImmutable::parse($end->toDateString())->startOfMonth() : null;
    }

    /**
     * Whether the proposal's quarter ends in the month of the given day:
     * the third, sixth, ... month counted from its start month, while the
     * proposal runs (never after its last month).
     */
    public static function endsIn(Proposal $proposal, CarbonImmutable $month): bool
    {
        $start = self::startOf($proposal);
        $monthsSinceStart = ($month->year - $start->year) * 12 + ($month->month - $start->month);

        $lastMonth = self::lastMonthOf($proposal);

        return $monthsSinceStart >= 0
            && $monthsSinceStart % 3 === 2
            && ($lastMonth === null || $month->startOfMonth()->lessThanOrEqualTo($lastMonth));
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
