<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Enums\MonthlyReportStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Models\MonthlyReport;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Support\MonthlyReportLineBuilder;
use App\Support\ReportTemplatePrefiller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager brings a retired line of a report template back (the
 * undo of RetireReportTemplateLine). It becomes `confirmed` again and
 * RESTARTS from this month (user decision, 2026-12-09): a line retired
 * before this month gets `effective_from` = the first of this month, so the
 * drafts of the months it was stopped never start asking it; one retired
 * this month keeps its start, as nothing was skipped. Its window ends where
 * pre-fill ends it (ReportTemplatePrefiller::windowEndOf()). This month's
 * draft gets the line at once (MonthlyReportLineBuilder::build()); later
 * months get it when they are prepared; submitted and validated reports
 * keep what they were built with. Only a `retired` line can come back, and
 * only while its target still has months to report from this month on.
 */
final class BringBackReportTemplateLine
{
    public function __construct(
        private ReportTemplatePrefiller $prefiller,
        private MonthlyReportLineBuilder $builder,
    ) {}

    /**
     * @throws ModelNotFoundException<ReportTemplateLine> when the line is not on this template
     * @throws ValidationException when the line is not retired (any more) or its months are over
     */
    public function handle(ReportTemplate $template, int $lineId): ReportTemplateLine
    {
        return DB::transaction(function () use ($template, $lineId): ReportTemplateLine {
            Gate::authorize('manage', $template);

            $line = $template->lines()->whereKey($lineId)->lockForUpdate()->firstOrFail();

            if ($line->status !== ReportTemplateLineStatus::Retired) {
                throw ValidationException::withMessages(['template' => __('report_templates.stale')]);
            }

            $thisMonth = today()->startOfMonth()->toImmutable();
            $end = $this->prefiller->windowEndOf($line);

            if ($end === null || $end->lessThan($thisMonth)) {
                throw ValidationException::withMessages(['template' => __('report_templates.tab.bring_back_over')]);
            }

            $stoppedBefore = $line->effective_to !== null && $line->effective_to->lessThan($thisMonth);

            $line->forceFill([
                'status' => ReportTemplateLineStatus::Confirmed,
                'effective_from' => ($stoppedBefore && $line->effective_from->lessThan($thisMonth) ? $thisMonth : $line->effective_from)->toDateString(),
                'effective_to' => $end->toDateString(),
            ])->save();

            $draft = MonthlyReport::query()
                ->where('report_template_id', $template->id)
                ->where('period', $thisMonth->toDateString())
                ->where('status', MonthlyReportStatus::Draft->value)
                ->first();

            if ($draft !== null) {
                $this->builder->build($draft);
            }

            return $line;
        });
    }
}
