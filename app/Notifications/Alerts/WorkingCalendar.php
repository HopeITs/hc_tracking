<?php

declare(strict_types=1);

namespace App\Notifications\Alerts;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;

/**
 * Counts in the admin-configured working days. Every deadline, overdue,
 * escalation and stall offset goes through here.
 */
final class WorkingCalendar
{
    /**
     * How far the nearest working day is searched: a year of holidays.
     */
    private const MaxSearchDays = 366;

    /**
     * @param  list<int>|null  $days  a project's own ISO working days; null = the global setting
     * @param  (Closure(CarbonInterface): bool)|null  $isHoliday  official holidays, skipped like weekends; null = none
     */
    public function __construct(private NotificationSettings $settings, private ?array $days = null, private ?Closure $isHoliday = null) {}

    /**
     * The same calendar that also skips official holidays (see
     * App\Support\HrHolidays::forPlace()). Opt-in: the month deadlines and
     * the alert scanners still count weekdays only.
     *
     * @param  Closure(CarbonInterface): bool  $isHoliday
     */
    public function withHolidays(Closure $isHoliday): self
    {
        return new self($this->settings, $this->days, $isHoliday);
    }

    /**
     * The working day right after the given day: a return made today is due
     * by the end of the next working day (weekends and holidays skipped).
     */
    public function nextWorkingDayAfter(CarbonInterface $day): CarbonImmutable
    {
        return $this->addWorkingDays($day, 1);
    }

    /**
     * The same calendar over the given ISO working days, or the global days
     * when the list is null, empty or invalid (Y-03: a template's days come
     * through MonthlyReportPeriods::workingDaysOf()). No query.
     *
     * @param  array<int, mixed>|null  $days
     */
    public function forDays(?array $days): self
    {
        if ($days === null || $days === []) {
            return new self($this->settings);
        }

        foreach ($days as $day) {
            if (! is_int($day) || $day < 1 || $day > 7) {
                return new self($this->settings);
            }
        }

        $days = array_values(array_unique($days));
        sort($days);

        return new self($this->settings, $days);
    }

    public function isWorkingDay(CarbonInterface $day): bool
    {
        return in_array($day->dayOfWeekIso, $this->workingDays(), true)
            && ($this->isHoliday === null || ! ($this->isHoliday)($day));
    }

    /**
     * Working days d with $from < d <= $to, by whole calendar dates.
     */
    public function workingDaysBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        $start = CarbonImmutable::parse($from)->startOfDay();
        $end = CarbonImmutable::parse($to)->startOfDay();

        if ($end->lte($start)) {
            return 0;
        }

        $calendarDays = (int) $start->diffInDays($end);
        $fullWeeks = intdiv($calendarDays, 7);
        $count = $fullWeeks * count($this->workingDays());

        for ($day = $start->addDays($fullWeeks * 7 + 1); $day->lte($end); $day = $day->addDay()) {
            if ($this->isWorkingDay($day)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The given day when it is a working day, else the nearest working day
     * before it. Holidays can run longer than a week, so the search goes back
     * up to a year; a calendar with no working day in that year (never in
     * practice) answers the given day itself.
     */
    public function lastWorkingDayOnOrBefore(CarbonInterface $day): CarbonImmutable
    {
        return $this->nearestWorkingDay(CarbonImmutable::parse($day)->startOfDay(), -1);
    }

    /**
     * The given day when it is a working day, else the nearest working day
     * after it, searched up to a year ahead (see lastWorkingDayOnOrBefore()).
     */
    public function firstWorkingDayOnOrAfter(CarbonInterface $day): CarbonImmutable
    {
        return $this->nearestWorkingDay(CarbonImmutable::parse($day)->startOfDay(), 1);
    }

    public function addWorkingDays(CarbonInterface $from, int $days): CarbonImmutable
    {
        $day = CarbonImmutable::parse($from)->startOfDay();

        while ($days > 0) {
            $day = $day->addDay();

            if ($this->isWorkingDay($day)) {
                $days--;
            }
        }

        return $day;
    }

    /**
     * Weeks always start on Monday here (ISO), whatever the reader's locale:
     * Carbon's locale-dependent default starts an Arabic week on Saturday.
     */
    public function firstWorkingDayOfNextWeek(CarbonInterface $now): CarbonImmutable
    {
        return $this->firstWorkingDayOnOrAfter($this->startOfIsoWeek($now)->addWeek());
    }

    /**
     * The Monday that starts the ISO week containing the day.
     */
    public function startOfIsoWeek(CarbonInterface $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day)->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * Walk from the day one day at a time in the direction (-1 back, 1
     * ahead) until a working day, for at most MaxSearchDays steps.
     */
    private function nearestWorkingDay(CarbonImmutable $day, int $direction): CarbonImmutable
    {
        for ($step = 0, $candidate = $day; $step <= self::MaxSearchDays; $step++, $candidate = $candidate->addDays($direction)) {
            if ($this->isWorkingDay($candidate)) {
                return $candidate;
            }
        }

        return $day;
    }

    /**
     * @return list<int> ISO weekday numbers; all seven when misconfigured empty
     */
    private function workingDays(): array
    {
        if ($this->days !== null) {
            return $this->days;
        }

        $days = array_values(array_map('intval', (array) $this->settings->get('working_days')));

        return $days === [] ? [1, 2, 3, 4, 5, 6, 7] : $days;
    }
}
