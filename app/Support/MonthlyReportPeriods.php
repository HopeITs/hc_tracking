<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\ReportTemplate;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\WorkingCalendar;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The one read helper for a template's monthly report months (contracts §13,
 * §13.1 item 2, D-08, D-76): which months exist, which are required, whether
 * a month has started, when it is due, whether it is overdue and whether a
 * report may be submitted yet. Every listener, command, policy and page
 * reads months and due-ness through here. Sequencing is per template: a
 * month of another template at the same place never blocks this one.
 *
 * The one rule for "required": every generated month that has started and
 * falls inside its center's period must be reported, whether or not
 * indicators are due in it (a month with none is still closed with its
 * beneficiaries table and supporting file). Its lines are built once it
 * starts (MonthlyReportLineBuilder::buildStartedDrafts(), the daily prepare),
 * never decided by whether they exist yet. The Report Tracker, the deadline
 * alerts and the calendar all read it here.
 *
 * The center's period (spec 2026-12-09 §5): a template reports for one place,
 * and each of its proposals has a center there — an HR center of a row, or
 * the row itself for field work and a center not set — with its own joined
 * and stopped dates. A month is inside when one of those centers had joined
 * by the month's end and had not stopped before it began: a center stopped
 * on 15 June still owes June, not July, while the other HR centers of its
 * row keep owing. A proposal with no center at the place limits nothing.
 * The proposal's own window is the generator's (MonthlyReportGenerator::windowOf()).
 *
 * for() loads the template's months once; everything else answers from
 * memory. Days are counted on the working days of the template's location
 * row (workingDaysOf(), read through PlaceBridge), skipping the HR holidays
 * of its place (HrHolidays::forPlace()).
 */
final class MonthlyReportPeriods
{
    /**
     * A row (`ip_r`) of the template's place had joined by the end of the
     * report's month and had not stopped before it began.
     */
    private const RowHoldsMonth = '(ip_r.joined_on is null or ip_r.joined_on < date_add(monthly_reports.period, interval 1 month))'
        .' and (ip_r.stopped_on is null or ip_r.stopped_on >= monthly_reports.period)';

    /**
     * The same for one HR center (`ip_c`) of such a row.
     */
    private const CenterHoldsMonth = '(ip_c.joined_on is null or ip_c.joined_on < date_add(monthly_reports.period, interval 1 month))'
        .' and (ip_c.stopped_on is null or ip_c.stopped_on >= monthly_reports.period)';

    /**
     * Each month's due date once counted, by 'Y-m': counting walks the calendar day by day.
     *
     * @var array<string, CarbonImmutable>
     */
    private array $dueDates = [];

    /**
     * @param  Collection<int, MonthlyReport>  $reports  the template's reports, oldest first
     * @param  list<array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>|null  $centerDates  the joined and stopped dates of the template's centers; null = not read yet (or not limited)
     */
    private function __construct(
        private Collection $reports,
        private WorkingCalendar $calendar,
        private NotificationSettings $settings,
        private ?array $centerDates,
        private ?ReportTemplate $lazyTemplate,
    ) {}

    public static function for(ReportTemplate $template): self
    {
        $reports = MonthlyReport::query()
            ->where('report_template_id', $template->id)
            ->orderBy('period')
            ->get(['id', 'report_template_id', 'period', 'status', 'revised_due_on']);

        $periods = self::fromLoaded($template, $reports, self::workingDaysOf([$template])[$template->id] ?? null);
        $periods->lazyTemplate = $template;

        return $periods;
    }

    /**
     * The same helper over reports already loaded by the caller (the
     * template's reports, oldest first) and the
     * template's working days from workingDaysOf(), for scanners reading
     * many templates at once. No query.
     *
     * The center's period limits the required months only when the caller
     * hands it in (centerDatesOf()); without it every started month counts,
     * so a caller that did not filter its query with whereRequired() passes
     * it.
     *
     * @param  Collection<int, MonthlyReport>  $reports
     * @param  list<int>|null  $workingDays  null = the global working days
     * @param  list<array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>|null  $centerDates  from centerDatesOf()
     */
    public static function fromLoaded(ReportTemplate $template, Collection $reports, ?array $workingDays, ?array $centerDates = null): self
    {
        // The working days, with the HR holidays of the place's center, city and program skipped too:
        // a holiday never counts as a day to report in, nor as the last working day of a month.
        $calendar = app(WorkingCalendar::class)->forDays($workingDays)->withHolidays(HrHolidays::forPlace($template->place()));

        return new self($reports, $calendar, app(NotificationSettings::class), $centerDates, null);
    }

    /**
     * The ISO working days of each template, read from its location row
     * (PlaceBridge::rowsFor(), Y-18) in a fixed number of queries; null when
     * it has none (the global days apply).
     *
     * @param  iterable<ReportTemplate>  $templates
     * @return array<int, list<int>|null> template id => working days
     */
    public static function workingDaysOf(iterable $templates): array
    {
        $result = [];

        foreach (app(PlaceBridge::class)->rowsFor($templates) as $templateId => $row) {
            $days = $row?->working_days;
            $result[$templateId] = is_array($days) && $days !== [] ? array_values($days) : null;
        }

        return $result;
    }

    /**
     * The centers each template reports for, one entry per center of each of
     * its proposals at its place: the proposal, the row and the HR center
     * (null for field work and a center not set). A proposal with no row at
     * the place gets one entry with no row. Three queries, whatever the
     * number of templates; each row comes with its proposal and centers set.
     *
     * @param  iterable<ReportTemplate>  $templates
     * @return array<int, list<array{proposal: Proposal, row: ProposalLocation|null, center: ProposalLocationCenter|null}>> template id => its centers
     */
    public static function centersOf(iterable $templates): array
    {
        $templates = collect($templates)->keyBy('id');
        $result = array_fill_keys($templates->keys()->all(), []);

        if ($templates->isEmpty()) {
            return $result;
        }

        $links = DB::table('proposal_report_template')->whereIn('report_template_id', $templates->keys()->all())->orderBy('proposal_id')->get(['report_template_id', 'proposal_id']);
        $proposalIds = array_values(array_unique($links->pluck('proposal_id')->map(fn (mixed $id): int => (int) $id)->all()));

        if ($proposalIds === []) {
            return $result;
        }

        $proposals = Proposal::query()->whereKey($proposalIds)->get(MonthlyReportGenerator::WindowColumns)->keyBy('id');
        $rows = ProposalLocation::query()->whereIn('proposal_id', $proposalIds)->whereNotNull('program_id')->with('centers')->orderBy('id')->get();

        foreach ($rows as $row) {
            $row->setRelation('proposal', $proposals->get($row->proposal_id));
        }

        $rowsByProposal = $rows->groupBy('proposal_id');

        foreach ($links as $link) {
            $template = $templates->get((int) $link->report_template_id);
            $proposal = $proposals->get((int) $link->proposal_id);

            if (! $template instanceof ReportTemplate || ! $proposal instanceof Proposal) {
                continue;
            }

            $place = $template->place();
            $entries = [];

            foreach ($rowsByProposal->get($proposal->id, collect()) as $row) {
                if (self::sitsAt($row, $place)) {
                    $entries = [...$entries, ...self::centersAt($row, $place, $proposal)];
                }
            }

            $result[$template->id] = [...$result[$template->id], ...($entries === [] ? [['proposal' => $proposal, 'row' => null, 'center' => null]] : $entries)];
        }

        return $result;
    }

    /**
     * The joined and stopped dates of each template's centers (centersOf()),
     * for fromLoaded(). A proposal with no center at the place gives an entry
     * with neither date, which limits nothing.
     *
     * @param  iterable<ReportTemplate>  $templates
     * @return array<int, list<array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>> template id => [joined on, stopped on] per center
     */
    public static function centerDatesOf(iterable $templates): array
    {
        return array_map(
            fn (array $centers): array => array_map(fn (array $entry): array => match (true) {
                $entry['center'] !== null => [$entry['center']->joined_on, $entry['center']->stopped_on],
                $entry['row'] !== null => [$entry['row']->joined_on, $entry['row']->stopped_on],
                default => [null, null],
            }, $centers),
            self::centersOf($templates),
        );
    }

    /**
     * Limit a monthly report query to the required months (the class rule):
     * the months that have started and fall inside their center's period.
     * For readers that query reports themselves, such as the calendar and
     * the deadline alerts.
     *
     * @template TBuilder of Builder<MonthlyReport>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereRequired(Builder $query): Builder
    {
        return self::whereInsidePeriod($query->whereDate('period', '<=', CarbonImmutable::today()->toDateString()));
    }

    /**
     * Limit a monthly report query to the months inside their center's
     * period (the class rule): the SQL twin of isInsidePeriod() over
     * centerDatesOf(). A template with no proposal, or a proposal with no
     * center at the template's place, limits nothing.
     *
     * @template TBuilder of Builder<MonthlyReport>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereInsidePeriod(Builder $query): Builder
    {
        $centerOf = fn (QueryBuilder $center): QueryBuilder => $center->selectRaw('1')
            ->from('proposal_location_centers as ip_c')
            ->whereColumn('ip_c.proposal_location_id', 'ip_r.id');
        $rowAtPlace = fn (QueryBuilder $row): QueryBuilder => $row->selectRaw('1')
            ->from('proposal_locations as ip_r')
            ->whereColumn('ip_r.proposal_id', 'ip_l.proposal_id')
            ->whereColumn('ip_r.city_id', 'ip_t.city_id')
            ->whereColumn('ip_r.program_id', 'ip_t.program_id');

        $query->where(fn (Builder $inside) => $inside
            ->whereNotExists(fn (QueryBuilder $link) => $link->selectRaw('1')
                ->from('proposal_report_template as ip_n')
                ->whereColumn('ip_n.report_template_id', 'monthly_reports.report_template_id'))
            ->orWhereExists(fn (QueryBuilder $link) => $link->selectRaw('1')
                ->from('proposal_report_template as ip_l')
                ->join('report_templates as ip_t', 'ip_t.id', '=', 'ip_l.report_template_id')
                ->whereColumn('ip_l.report_template_id', 'monthly_reports.report_template_id')
                ->where(fn (QueryBuilder $center) => $center
                    // No center of this proposal at the place: nothing to limit.
                    ->whereNotExists(fn (QueryBuilder $row) => $rowAtPlace($row)->where(fn (QueryBuilder $match) => $match
                        ->where(fn (QueryBuilder $field) => $field->where('ip_t.city_wide', true)->where('ip_r.city_wide', true))
                        ->orWhere(fn (QueryBuilder $one) => $one->where('ip_t.city_wide', false)->whereNotNull('ip_t.center_id')
                            ->whereExists(fn (QueryBuilder $hr) => $centerOf($hr)->whereColumn('ip_c.center_id', 'ip_t.center_id')))
                        ->orWhere(fn (QueryBuilder $unset) => $unset->where('ip_t.city_wide', false)->whereNull('ip_t.center_id'))))
                    // Or one of its centers there holds the month.
                    ->orWhereExists(fn (QueryBuilder $row) => $rowAtPlace($row)->where(fn (QueryBuilder $match) => $match
                        ->where(fn (QueryBuilder $field) => $field->where('ip_t.city_wide', true)->where('ip_r.city_wide', true)->whereRaw(self::RowHoldsMonth))
                        ->orWhere(fn (QueryBuilder $one) => $one->where('ip_t.city_wide', false)->whereNotNull('ip_t.center_id')
                            ->whereExists(fn (QueryBuilder $hr) => $centerOf($hr)->whereColumn('ip_c.center_id', 'ip_t.center_id')->whereRaw(self::CenterHoldsMonth)))
                        ->orWhere(fn (QueryBuilder $unset) => $unset->where('ip_t.city_wide', false)->whereNull('ip_t.center_id')
                            ->where(fn (QueryBuilder $either) => $either
                                ->where(fn (QueryBuilder $own) => $own->whereNotExists(fn (QueryBuilder $hr) => $centerOf($hr))->whereRaw(self::RowHoldsMonth))
                                ->orWhereExists(fn (QueryBuilder $hr) => $centerOf($hr)->whereRaw(self::CenterHoldsMonth)))))))));

        return $query;
    }

    /**
     * Whether the report's month must be reported (the class rule): it has
     * started and falls inside its center's period.
     */
    public function isRequired(MonthlyReport $report): bool
    {
        return $this->hasStarted($report->period) && $this->isInsidePeriod($report->period);
    }

    /**
     * Whether the month falls inside the period of one of the template's
     * centers (the class rule): it had joined by the month's end and had
     * not stopped before the month began. The PHP twin of
     * whereInsidePeriod().
     */
    public function isInsidePeriod(CarbonImmutable $month): bool
    {
        if ($this->centerDates === null && $this->lazyTemplate !== null) {
            $this->centerDates = self::centerDatesOf([$this->lazyTemplate])[$this->lazyTemplate->id] ?? [];
        }

        if ($this->centerDates === null || $this->centerDates === []) {
            return true;
        }

        $first = $month->startOfMonth();
        $last = $month->endOfMonth()->startOfDay();

        foreach ($this->centerDates as [$joinedOn, $stoppedOn]) {
            if (($joinedOn === null || $joinedOn->lte($last)) && ($stoppedOn === null || $stoppedOn->gte($first))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the row stands at the place: same city and program, and the
     * place's center on it, its field work, or any row for a center not set
     * (as PlaceBridge::rowsFor() matches them).
     */
    private static function sitsAt(ProposalLocation $row, ReportPlace $place): bool
    {
        return $row->city_id === $place->cityId
            && (int) $row->program_id === $place->programId
            && match (true) {
                $place->cityWide => (bool) $row->city_wide,
                $place->centerId !== null => $row->centers->contains('center_id', $place->centerId),
                default => true,
            };
    }

    /**
     * The centers of a row a template at the place reports for: the place's
     * HR center, the row itself for field work, and for a center not set
     * every HR center of the row (or the row when it has none).
     *
     * @return list<array{proposal: Proposal, row: ProposalLocation, center: ProposalLocationCenter|null}>
     */
    private static function centersAt(ProposalLocation $row, ReportPlace $place, Proposal $proposal): array
    {
        $centers = match (true) {
            $place->cityWide => [],
            $place->centerId !== null => array_values($row->centers->filter(fn (ProposalLocationCenter $center): bool => $center->center_id === $place->centerId)->all()),
            default => array_values($row->centers->all()),
        };

        if ($centers === []) {
            return [['proposal' => $proposal, 'row' => $row, 'center' => null]];
        }

        return array_map(fn (ProposalLocationCenter $center): array => ['proposal' => $proposal, 'row' => $row, 'center' => $center], $centers);
    }

    /**
     * Whether the report is late: a required month still in draft after the
     * deadline it is held to now (effectiveDueDate()).
     */
    public function isOverdue(MonthlyReport $report): bool
    {
        return $report->status === MonthlyReportStatus::Draft
            && $this->isRequired($report)
            && CarbonImmutable::today()->greaterThan($this->effectiveDueDate($report));
    }

    /**
     * The required months not yet submitted: the months that have a
     * deadline the alert scanners watch (§13.1 item 2).
     *
     * @return list<MonthlyReport>
     */
    public function openRequiredReports(): array
    {
        return array_values($this->reports
            ->filter(fn (MonthlyReport $report): bool => $report->status === MonthlyReportStatus::Draft && $this->isRequired($report))
            ->all());
    }

    /**
     * Every generated month, oldest first.
     *
     * @return list<CarbonImmutable>
     */
    public function months(): array
    {
        return array_values($this->reports->map(fn (MonthlyReport $report): CarbonImmutable => $report->period)->all());
    }

    /**
     * The required months (the class rule), oldest first: the generated
     * months that have started. They must be reported, have deadlines and
     * raise alerts.
     *
     * @return list<CarbonImmutable>
     */
    public function requiredMonths(): array
    {
        return array_values($this->reports
            ->filter(fn (MonthlyReport $report): bool => $this->isRequired($report))
            ->map(fn (MonthlyReport $report): CarbonImmutable => $report->period)
            ->all());
    }

    /**
     * Whether the month has begun. A month that has not started is never
     * due, overdue or open for entry.
     */
    public function hasStarted(CarbonImmutable $month): bool
    {
        return $month->startOfMonth()->lessThanOrEqualTo(CarbonImmutable::today());
    }

    /**
     * The day the month's report is due: the configured number of working
     * days after the end of the month.
     */
    public function dueDate(CarbonImmutable $month): CarbonImmutable
    {
        return $this->dueDates[$month->format('Y-m')] ??= $this->calendar->addWorkingDays($month->endOfMonth(), (int) $this->settings->get('monthly_report_due_working_days'));
    }

    /**
     * The deadline the report is held to now: the one set when it was
     * returned after its own deadline (`revised_due_on`), or else the
     * month's own deadline. Everything that says "overdue" reads this, so a
     * returned report is late only once its new deadline has passed.
     */
    public function effectiveDueDate(MonthlyReport $report): CarbonImmutable
    {
        return $report->revised_due_on ?? $this->dueDate($report->period);
    }

    /**
     * The deadline for a report sent back to the preparer on the given day:
     * returned by its validator, or reopened by a granted reopen request
     * (Dynamic Deadline and 1-Business-Day rules, Managers UAT 2026-11-10).
     *
     * Sent back on or before its own deadline, the report keeps that deadline
     * (null: nothing to store). Sent back after it, the preparer gets until
     * the end of the next working day, on the template's working days with
     * official holidays skipped too.
     */
    public function revisedDueDateWhenSentBack(MonthlyReport $report, CarbonImmutable $sentBackOn): ?CarbonImmutable
    {
        if (! $sentBackOn->startOfDay()->greaterThan($this->dueDate($report->period))) {
            return null;
        }

        return $this->calendar->nextWorkingDayAfter($sentBackOn);
    }

    /**
     * Why the report cannot be submitted yet, or null when it may be: not
     * before the last working day of its month, and not while any earlier
     * month inside the center's period is still a draft, with or without
     * lines (the earliest is named), so no month can be skipped. Completeness
     * and evidence are checked on submit.
     */
    public function canSubmit(MonthlyReport $report): ?string
    {
        $month = $report->period->startOfMonth();

        if (CarbonImmutable::today()->lessThan($this->calendar->lastWorkingDayOnOrBefore($month->endOfMonth()))) {
            return __('monthly_reports.submit_too_early');
        }

        $unsubmitted = $this->reports
            ->first(fn (MonthlyReport $earlier): bool => $earlier->period->lessThan($month)
                && $earlier->status === MonthlyReportStatus::Draft
                && $this->isInsidePeriod($earlier->period));

        if ($unsubmitted !== null) {
            return __('monthly_reports.submit_previous_first', ['month' => $unsubmitted->period->translatedFormat('F Y')]);
        }

        return null;
    }
}
