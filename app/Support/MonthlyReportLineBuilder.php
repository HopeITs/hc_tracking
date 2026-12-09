<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\DonorAttribution;
use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportEntryKind;
use App\Enums\MonthlyReportStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Models\Indicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the lines of a draft monthly report from its template's lines
 * (D-76, contracts §13 "Lines of month M", §13.1 item 1, D-38).
 *
 * The lines of month M are the template lines due in M, confirmed or
 * retired up to their retire month (ReportTemplateLine::isDueIn()), whose
 * target's window covers M
 * (PlanIndicator::coverableWindow()), grouped by library indicator: one
 * `monthly_report_lines` row per library indicator and one share per target
 * in both attribution modes. A line is `meal` when any of its template
 * lines is. Each share's fixed denominator is its template line's; the
 * line's is their sum in a `split` program and the highest in a `shared`
 * one.
 *
 * Only drafts are built. A build adds the missing lines and shares and
 * removes none, then brings the existing ones in line with the template
 * (reconcile()): who enters each line, the fixed denominators, the figures
 * of a fixed-ratio line recomputed on them and, in a `shared` program, the
 * line's figures copied to every share (a share added later carries the
 * number already entered once for the place). Entered figures are never
 * wiped, so running it again changes nothing. Submitted and validated
 * reports are never touched.
 *
 * A system writer with no Gate: the prepare and backfill commands, the
 * generation listener and SaveReportTemplateLine call it, and the T17A
 * actions OpenMonthlyReport and RefreshMonthlyReportLines (slice 3)
 * authorise before calling it. The report row is locked and the unique
 * indexes back the inserts; the query count does not grow with the number
 * of lines when nothing changes.
 */
final class MonthlyReportLineBuilder
{
    /**
     * The template line statuses that can be due in a month
     * (ReportTemplateLine::isDueIn()): confirmed, and retired up to its
     * retire month.
     */
    public const ReportableStatuses = [ReportTemplateLineStatus::Confirmed, ReportTemplateLineStatus::Retired];

    public function canCarryMeasurement(Indicator $indicator, CarbonImmutable $date): bool
    {
        $month = $date->startOfMonth();
        $hasShare = MonthlyReportLineShare::query()
            ->whereHas('planIndicator', fn ($query) => $query->where('indicator_id', $indicator->id))
            ->whereHas('line.monthlyReport', fn ($query) => $query->where('period', $month->toDateString()))
            ->exists();

        if ($hasShare) {
            return true;
        }

        return $indicator->library_indicator_id !== null
            && ReportTemplateLine::query()
                ->whereIn('status', self::ReportableStatuses)
                ->whereHas('planIndicator', fn ($query) => $query->where('indicator_id', $indicator->id))
                ->with(['planIndicator.indicator.libraryIndicator', 'planIndicator.source'])
                ->get()
                ->contains(fn (ReportTemplateLine $line): bool => $line->isDueIn($month) && self::covers($line->planIndicator, $month));
    }

    /**
     * Add the missing lines and shares of a draft report, then bring its
     * existing lines in line with the template (reconcile()).
     *
     * @return array{lines: int, shares: int} rows created
     */
    public function build(MonthlyReport $report): array
    {
        return $this->update($report, addMissing: true);
    }

    /**
     * Bring the lines a draft already has in line with the template
     * (reconcile()), adding nothing: a template line edit reaches the drafts
     * at once, while new lines and shares wait for the preparer's Refresh.
     */
    public function reconcileDraft(MonthlyReport $report): void
    {
        $this->update($report, addMissing: false);
    }

    /**
     * Build every draft of the template whose month has started and that
     * has no line yet: a started month always carries its lines, whether or
     * not anyone opened it. Drafts already built are left to their
     * preparer's Refresh; months not started to the daily prepare.
     *
     * @return int lines created
     */
    public function buildStartedDrafts(ReportTemplate $template): int
    {
        return (int) $this->startedDrafts($template)
            ->whereDoesntHave('lines')
            ->get(['id', 'report_template_id', 'period', 'status'])
            ->sum(fn (MonthlyReport $report): int => $this->build($report)['lines']);
    }

    /**
     * Apply the template's current lines to every started draft that has
     * lines (reconcileDraft()): who enters them and the fixed denominators,
     * with the fixed-ratio figures recomputed. Submitted and validated
     * reports keep what they were built with.
     */
    public function reconcileStartedDrafts(ReportTemplate $template): void
    {
        $this->startedDrafts($template)
            ->whereHas('lines')
            ->get(['id', 'report_template_id', 'period', 'status'])
            ->each(fn (MonthlyReport $report) => $this->reconcileDraft($report));
    }

    /**
     * The template's drafts whose month has started
     * (MonthlyReportPeriods::hasStarted()), oldest first.
     *
     * @return Builder<MonthlyReport>
     */
    private function startedDrafts(ReportTemplate $template): Builder
    {
        return MonthlyReport::query()
            ->where('report_template_id', $template->id)
            ->where('status', MonthlyReportStatus::Draft)
            ->whereDate('period', '<=', CarbonImmutable::today()->toDateString())
            ->orderBy('period');
    }

    /**
     * Lock the draft, plan its month, optionally add the missing lines and
     * shares, then reconcile. A report that is not a draft is left alone.
     *
     * @return array{lines: int, shares: int} rows created
     */
    private function update(MonthlyReport $report, bool $addMissing): array
    {
        return DB::transaction(function () use ($report, $addMissing): array {
            $locked = MonthlyReport::query()->whereKey($report->id)->lockForUpdate()->first(['id', 'report_template_id', 'period', 'status']);

            if ($locked === null || $locked->status !== MonthlyReportStatus::Draft) {
                return ['lines' => 0, 'shares' => 0];
            }

            $template = ReportTemplate::query()->with('program:id,donor_attribution')->findOrFail($locked->report_template_id);
            $attribution = self::attributionOf($template);
            $planned = $this->plannedLines($this->templateLines($template), $locked->period, $attribution);
            $created = ! $addMissing || $planned === [] ? ['lines' => 0, 'shares' => 0] : $this->insert($locked, $planned);

            $this->reconcile($locked, $planned, $attribution);

            return $created;
        });
    }

    /**
     * The template's lines that can be due (ReportableStatuses), with what
     * isDueIn() and the target window read eager-loaded. Load once, then
     * plan many months.
     *
     * @return Collection<int, ReportTemplateLine>
     */
    public function templateLines(ReportTemplate $template): Collection
    {
        return ReportTemplateLine::query()
            ->where('report_template_id', $template->id)
            ->whereIn('status', self::ReportableStatuses)
            ->with(['planIndicator.indicator.libraryIndicator', 'planIndicator.source'])
            ->orderBy('id')
            ->get();
    }

    /**
     * The lines month M should have, keyed by library indicator id. Pure: no
     * query once the template lines are loaded.
     *
     * @param  Collection<int, ReportTemplateLine>  $templateLines
     * @return array<int, array{entered_by: IndicatorCollector, fixed_denominator: ?int, shares: array<int, ?int>}> shares: plan_indicator id => fixed denominator
     */
    public function plannedLines(Collection $templateLines, CarbonImmutable $month, DonorAttribution $attribution): array
    {
        $month = $month->startOfMonth();
        $groups = [];

        foreach ($templateLines as $templateLine) {
            $target = $templateLine->planIndicator;
            $libraryId = $target->indicator->library_indicator_id;

            if ($libraryId === null || ! $templateLine->isDueIn($month) || ! self::covers($target, $month)) {
                continue;
            }

            $groups[$libraryId] ??= ['entered_by' => IndicatorCollector::ProjectTeam, 'fixed_denominator' => null, 'shares' => []];
            $groups[$libraryId]['shares'][$target->id] = $templateLine->fixed_denominator;

            if ($templateLine->entered_by === IndicatorCollector::Meal) {
                $groups[$libraryId]['entered_by'] = IndicatorCollector::Meal;
            }
        }

        foreach ($groups as $libraryId => $group) {
            $denominators = array_values(array_filter($group['shares'], fn (?int $denominator): bool => $denominator !== null));

            $groups[$libraryId]['fixed_denominator'] = $denominators === [] ? null : match ($attribution) {
                DonorAttribution::Split => array_sum($denominators),
                DonorAttribution::Shared => max($denominators),
            };
        }

        ksort($groups);

        return $groups;
    }

    /**
     * How many lines build() would add to the month: the planned lines the
     * report does not have yet. Read-only, for the dry runs. A report that
     * is not a draft gets none.
     *
     * @param  Collection<int, ReportTemplateLine>  $templateLines  from templateLines()
     * @param  MonthlyReport|null  $report  null for a month not generated yet; with `lines` loaded
     */
    public function missingLineCount(ReportTemplate $template, Collection $templateLines, CarbonImmutable $month, ?MonthlyReport $report): int
    {
        if ($report !== null && $report->status !== MonthlyReportStatus::Draft) {
            return 0;
        }

        $planned = array_keys($this->plannedLines($templateLines, $month, self::attributionOf($template)));
        $existing = $report === null ? [] : $report->lines->pluck('library_indicator_id')->map(fn (int|string $id): int => (int) $id)->all();

        return count(array_diff($planned, $existing));
    }

    /**
     * The donor attribution mode of the template's program (D-46). Load
     * `program` first.
     */
    public static function attributionOf(ReportTemplate $template): DonorAttribution
    {
        return $template->program->donor_attribution;
    }

    /**
     * Whether the target's window (proposal or plan year) covers the month.
     */
    private static function covers(PlanIndicator $target, CarbonImmutable $month): bool
    {
        $window = $target->coverableWindow();

        return $window !== null
            && $window[0]->startOfMonth()->lessThanOrEqualTo($month)
            && $window[1]->greaterThanOrEqualTo($month);
    }

    /**
     * Insert the missing lines, then the missing shares of every planned
     * line (an existing line may gain the share of a later proposal).
     *
     * @param  array<int, array{entered_by: IndicatorCollector, fixed_denominator: ?int, shares: array<int, ?int>}>  $planned
     * @return array{lines: int, shares: int}
     */
    private function insert(MonthlyReport $report, array $planned): array
    {
        $now = now();
        $lines = DB::table('monthly_report_lines')->insertOrIgnore(array_map(fn (int $libraryId, array $line): array => [
            'monthly_report_id' => $report->id,
            'library_indicator_id' => $libraryId,
            'entered_by' => $line['entered_by']->value,
            'fixed_denominator' => $line['fixed_denominator'],
            'not_measured' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_keys($planned), $planned));

        $lineIds = $report->lines()->whereIn('library_indicator_id', array_keys($planned))->pluck('id', 'library_indicator_id');
        $shares = [];

        foreach ($planned as $libraryId => $line) {
            foreach ($line['shares'] as $planIndicatorId => $fixedDenominator) {
                $shares[] = [
                    'monthly_report_line_id' => (int) $lineIds[$libraryId],
                    'plan_indicator_id' => $planIndicatorId,
                    'fixed_denominator' => $fixedDenominator,
                    'not_measured' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return ['lines' => $lines, 'shares' => DB::table('monthly_report_line_shares')->insertOrIgnore($shares)];
    }

    /**
     * Bring the draft's existing lines in line with the template, without
     * adding, removing or wiping anything (contracts §12.4: a template change
     * applies to the reports still in draft):
     *
     * - a planned line takes the template's `entered_by`, and each of its
     *   planned shares the fixed denominator of its template line;
     * - every line's fixed denominator is its shares' again (§13.1 item 1:
     *   `split` = Σ shares, `shared` = the highest);
     * - a fixed-ratio figure already entered is recomputed on the new
     *   denominator, as SaveMonthlyReportLines computes it;
     * - in `shared`, every share carries the line's figures (the place's one
     *   entry), so a share added after the entry is filled too.
     *
     * Saves only what changed, and moves the figures of those shares into
     * their existing `reports` mirrors; Submit creates the missing ones.
     *
     * @param  array<int, array{entered_by: IndicatorCollector, fixed_denominator: ?int, shares: array<int, ?int>}>  $planned
     */
    private function reconcile(MonthlyReport $report, array $planned, DonorAttribution $attribution): void
    {
        $lines = $report->lines()->with(['libraryIndicator', 'shares'])->get();

        foreach ($lines as $line) {
            $plan = $planned[$line->library_indicator_id] ?? null;

            if ($plan !== null) {
                $line->entered_by = $plan['entered_by'];

                foreach ($line->shares as $share) {
                    if (array_key_exists($share->plan_indicator_id, $plan['shares'])) {
                        $share->fixed_denominator = $plan['shares'][$share->plan_indicator_id];
                    }
                }
            }

            $line->fixed_denominator = self::lineDenominator($line->shares, $attribution);
            $this->recomputeFigures($line, $attribution);

            if ($line->isDirty()) {
                $line->save();
            }

            foreach ($line->shares as $share) {
                if (! $share->isDirty()) {
                    continue;
                }

                $figuresChanged = $share->isDirty(['value', 'numerator', 'denominator']);
                $share->save();

                if ($figuresChanged) {
                    DB::table('reports')->where('monthly_report_line_share_id', $share->id)->update([
                        'value' => $share->value,
                        'numerator' => $share->numerator,
                        'denominator' => $share->denominator,
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    /**
     * A line's fixed denominator from its shares': `split` = their sum,
     * `shared` = the highest; null when no share has one.
     *
     * @param  iterable<MonthlyReportLineShare>  $shares
     */
    private static function lineDenominator(iterable $shares, DonorAttribution $attribution): ?int
    {
        $denominators = [];

        foreach ($shares as $share) {
            if ($share->fixed_denominator !== null) {
                $denominators[] = $share->fixed_denominator;
            }
        }

        if ($denominators === []) {
            return null;
        }

        return match ($attribution) {
            DonorAttribution::Split => array_sum($denominators),
            DonorAttribution::Shared => max($denominators),
        };
    }

    /**
     * Recompute the stored figures that follow from the fixed denominators
     * and, in `shared`, copy the line's figures to every share. Only
     * assigns; reconcile() saves what changed.
     */
    private function recomputeFigures(MonthlyReportLine $line, DonorAttribution $attribution): void
    {
        $isFixedRatio = MonthlyReportEntryKind::for($line->libraryIndicator) === MonthlyReportEntryKind::FixedRatio;

        if ($attribution === DonorAttribution::Shared) {
            if ($isFixedRatio && $line->numerator !== null) {
                $line->fill(self::fixedRatioFigures((float) $line->numerator, $line->fixed_denominator));
            }

            foreach ($line->shares as $share) {
                $share->fill([
                    'value' => $line->value,
                    'numerator' => $line->numerator,
                    'denominator' => $line->denominator,
                    'not_measured' => $line->not_measured,
                ]);
            }

            return;
        }

        if (! $isFixedRatio) {
            return;
        }

        $changed = false;

        foreach ($line->shares as $share) {
            if ($share->numerator !== null) {
                $share->fill(self::fixedRatioFigures((float) $share->numerator, $share->fixed_denominator));
                $changed = $changed || $share->isDirty(['value', 'numerator', 'denominator']);
            }
        }

        if ($changed) {
            $line->fill(self::pooledFixedRatio($line->shares));
        }
    }

    /**
     * The value and denominator of a fixed-ratio count, as
     * SaveMonthlyReportLines computes them: count ÷ fixed denominator × 100.
     *
     * @return array{value: ?float, denominator: ?float, numerator?: null}
     */
    private static function fixedRatioFigures(float $count, ?int $fixedDenominator): array
    {
        if ($fixedDenominator !== null && $fixedDenominator > 0 && $count > $fixedDenominator) {
            // A count above the new fixed denominator (the template line was
            // edited) is one the page would refuse (above_fixed_denominator):
            // clear it so the line asks for its figure again instead of
            // sending more than 100%.
            return ['value' => null, 'numerator' => null, 'denominator' => (float) $fixedDenominator];
        }

        return [
            'value' => $fixedDenominator !== null && $fixedDenominator > 0 ? round($count / $fixedDenominator * 100, 2) : null,
            'denominator' => $fixedDenominator === null ? null : (float) $fixedDenominator,
        ];
    }

    /**
     * A `split` fixed-ratio line pooled from its shares, as
     * SaveMonthlyReportLines sums them: Σ numerator ÷ Σ denominator over the
     * shares that carry both (D-25).
     *
     * @param  iterable<MonthlyReportLineShare>  $shares
     * @return array{value: ?float, numerator: ?float, denominator: ?float}
     */
    private static function pooledFixedRatio(iterable $shares): array
    {
        $numerator = 0.0;
        $denominator = 0.0;
        $measured = false;

        foreach ($shares as $share) {
            if ($share->not_measured || $share->numerator === null || $share->denominator === null) {
                continue;
            }

            $numerator += (float) $share->numerator;
            $denominator += (float) $share->denominator;
            $measured = true;
        }

        if (! $measured || $denominator <= 0.0) {
            return ['value' => null, 'numerator' => null, 'denominator' => null];
        }

        return ['value' => round($numerator / $denominator * 100, 2), 'numerator' => $numerator, 'denominator' => $denominator];
    }
}
