<?php

declare(strict_types=1);

namespace App\Notifications\Recipients;

use App\Models\Activity;
use App\Models\ReportTemplate;
use App\Support\MonthlyReportPreparers;

/**
 * Report templates (contracts §15.2, T33): the responsibles of the template's
 * rows at its place are direct for `report_template.confirmed` and
 * `report_template.lines_added` (MonthlyReportPreparers, Y-18: it read the
 * template's project owner until `report_templates.project_id` was dropped);
 * the program manager comes through the resolver's cascade and MEAL + General
 * Management through the catalog's oversight. `report_template.pending` is
 * listener driven: PrefillReportTemplates passes the responsible officer and
 * the MEAL Manager slot itself.
 */
final class ReportTemplateRecipients extends ModuleRecipients
{
    public function directEmployeeIds(Activity $activity): array
    {
        $template = ReportTemplate::query()->find($activity->subject_id, ['id', 'city_id', 'program_id', 'center_id', 'city_wide']);

        return $this->uniqueIds([
            ...($template === null ? [] : app(MonthlyReportPreparers::class)->responsibleEmployeeIds($template)),
            ...$this->idsFromProperty($activity, 'employee_ids'),
        ]);
    }
}
