<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MonthlyReport;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\ReportTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates the missing `draft` monthly reports of a report template, one per
 * month (contracts §13 "generate", D-04b, D-05, D-76, Y-03). Months that
 * already have a report are left exactly as they are, whatever their status;
 * nothing is deleted. New drafts have no lines: MonthlyReportLineBuilder adds
 * them when the month starts.
 *
 * A system writer with no Gate: it runs from the template confirmation
 * listener, the backfill command and the seeders. The template row is
 * locked, so two runs on one template serialise, and the unique (template,
 * period) index backs the check. A report belongs to its template alone
 * (`monthly_reports.project_id` was dropped by Y-18). The months are written
 * in one bulk insert, so the query count does not grow with the period; no
 * activity is recorded per month. This class never reads `projects`.
 */
final class MonthlyReportGenerator
{
    /**
     * The proposal columns a template's window is read from
     * (MonthlyReportPeriods::centersOf()), for callers that eager-load
     * `proposals` on many templates at once.
     */
    public const WindowColumns = ['proposals.id', 'planned_date_begin', 'planned_date_end', 'actual_date_begin', 'actual_date_end', 'extended_date_end'];

    /**
     * Create the missing months from the month of $from to the month of $to.
     *
     * @return list<int> the ids of the reports created
     */
    public function generate(ReportTemplate $template, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DB::transaction(function () use ($template, $from, $to): array {
            $locked = ReportTemplate::query()->whereKey($template->id)->lockForUpdate()->firstOrFail();
            $missing = $this->missingMonths($locked, $from, $to);

            if ($missing === []) {
                return [];
            }

            return Activity::withoutRecording(fn (): array => $this->insert($locked, $missing));
        });
    }

    /**
     * The months between $from and $to (by month) that have no report of the
     * template yet, oldest first. Read-only, for the dry runs too.
     *
     * @return list<CarbonImmutable>
     */
    public function missingMonths(ReportTemplate $template, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $months = self::monthsBetween($from, $to);

        if ($months === []) {
            return [];
        }

        $existing = MonthlyReport::query()
            ->where('report_template_id', $template->id)
            ->whereBetween('period', [$months[0]->toDateString(), end($months)->toDateString()])
            ->pluck('period')
            ->map(fn (CarbonImmutable $period): string => $period->toDateString())
            ->all();

        return array_values(array_filter($months, fn (CarbonImmutable $month): bool => ! in_array($month->toDateString(), $existing, true)));
    }

    /**
     * The months the template reports for: from the earliest start to the
     * latest end of the periods of its centers (spec 2026-12-09 §5,
     * MonthlyReportPeriods::centersOf()). A center starts on its joined date,
     * else its proposal's start (`actual_date_begin`, else
     * `planned_date_begin`), and ends on its stop date, else its proposal's
     * end (`extended_date_end`, else `actual_date_end`, else
     * `planned_date_end`); a proposal with no center at the place gives its
     * own window. So a center stopped on 15 June gets no month after June.
     * Null when the template has no proposal with dates. Three queries, or
     * none when the caller hands in the template's centers (windowsOf()).
     *
     * @param  list<array{proposal: Proposal, row: ProposalLocation|null, center: ProposalLocationCenter|null}>|null  $centers  the template's entry of MonthlyReportPeriods::centersOf(); null = read them here
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function windowOf(ReportTemplate $template, ?array $centers = null): ?array
    {
        $centers ??= MonthlyReportPeriods::centersOf([$template])[$template->id] ?? [];

        $windows = array_map(fn (array $entry): array => match (true) {
            $entry['row'] !== null => $entry['row']->periodForCenter($entry['center']?->center_id),
            default => [$entry['proposal']->periodStart(), $entry['proposal']->periodEnd()],
        }, $centers);

        $windows = array_filter($windows, fn (array $window): bool => $window[0] !== null && $window[1] !== null);
        $starts = collect($windows)->map(fn (array $window): CarbonImmutable => $window[0]);
        $ends = collect($windows)->map(fn (array $window): CarbonImmutable => $window[1]);

        if ($starts->isEmpty() || $ends->isEmpty()) {
            return null;
        }

        /** @var CarbonImmutable $start */
        $start = $starts->min();
        /** @var CarbonImmutable $end */
        $end = $ends->max();

        return [$start, $end];
    }

    /**
     * windowOf() for many templates, with their centers read once for the
     * batch: three queries, whatever the number of templates.
     *
     * @param  iterable<ReportTemplate>  $templates
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}|null> template id => its window
     */
    public function windowsOf(iterable $templates): array
    {
        $templates = collect($templates);
        $centers = MonthlyReportPeriods::centersOf($templates);

        return $templates
            ->mapWithKeys(fn (ReportTemplate $template): array => [$template->id => $this->windowOf($template, $centers[$template->id] ?? [])])
            ->all();
    }

    /**
     * The first day of every month from the month of $from to the month of $to.
     *
     * @return list<CarbonImmutable>
     */
    public static function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $months = [];

        for ($month = $from->startOfMonth(); $month->lessThanOrEqualTo($to->startOfMonth()); $month = $month->addMonth()) {
            $months[] = $month;
        }

        return $months;
    }

    /**
     * Insert the months in one statement. The slug is
     * `report-{template id}-{month}` (Y-03 slice 3: no project in it). A month
     * whose slug is already taken is saved through the model instead, so
     * HasSlug adds its numeric suffix.
     *
     * @param  list<CarbonImmutable>  $months
     * @return list<int>
     */
    private function insert(ReportTemplate $template, array $months): array
    {
        $prefix = 'report-'.$template->id;
        $slugs = [];

        foreach ($months as $month) {
            $slugs[$month->toDateString()] = Str::slug($prefix.'-'.$month->format('Y-m'));
        }

        $taken = MonthlyReport::query()->whereIn('slug', array_values($slugs))->pluck('slug')->all();
        $now = now();
        $rows = [];

        foreach ($months as $month) {
            $slug = $slugs[$month->toDateString()];

            if (in_array($slug, $taken, true)) {
                $this->saveThroughModel($template, $month);

                continue;
            }

            $rows[] = [
                'slug' => $slug,
                'report_template_id' => $template->id,
                'period' => $month->toDateString(),
                'status' => MonthlyReportStatus::Draft->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('monthly_reports')->insertOrIgnore($rows);
        }

        return array_values(MonthlyReport::query()
            ->where('report_template_id', $template->id)
            ->whereIn('period', array_map(fn (CarbonImmutable $month): string => $month->toDateString(), $months))
            ->orderBy('period')
            ->pluck('id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all());
    }

    /**
     * Save one month through the model, so HasSlug suffixes a taken slug.
     */
    private function saveThroughModel(ReportTemplate $template, CarbonImmutable $month): void
    {
        $report = new MonthlyReport([
            'report_template_id' => $template->id,
            'period' => $month,
            'status' => MonthlyReportStatus::Draft,
        ]);

        $report->save();
    }
}
