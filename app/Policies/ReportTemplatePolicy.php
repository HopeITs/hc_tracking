<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\MealCoverage;
use App\Support\MonthlyReportPreparers;
use App\Support\Slots;

/**
 * A project's report template (contracts.md §12.4) is written by MEAL only:
 * holders of report-templates.manage who are the project's responsible MEAL
 * officer (MealCoverage::responsibleFor) or the MEAL Manager slot holder.
 * Its lines and questions follow the template. The responsible of a row at
 * its place and its program's manager read it (Y-18: the project's owner).
 */
class ReportTemplatePolicy
{
    /**
     * Determine whether the user can see the template: any MEAL holder, the
     * responsible of one of its rows and its program's manager.
     */
    public function view(User $user, ReportTemplate $reportTemplate): bool
    {
        if ($user->can('report-templates.manage')) {
            return true;
        }

        if ($user->employee_id === null) {
            return false;
        }

        return in_array($reportTemplate->program_id, $user->managedProgramIds(), true)
            || in_array($user->employee_id, app(MonthlyReportPreparers::class)->responsibleEmployeeIds($reportTemplate), true);
    }

    /**
     * Determine whether the user can edit, confirm or retire the template's
     * lines and questions.
     */
    public function manage(User $user, ReportTemplate $reportTemplate): bool
    {
        if (! $user->can('report-templates.manage') || $user->employee_id === null) {
            return false;
        }

        if ($user->employee_id === Slots::holderOf('meal_manager')) {
            return true;
        }

        return MealCoverage::covers($user->employee_id, $reportTemplate->place());
    }

    /**
     * Templates are never deleted.
     */
    public function delete(User $user, ReportTemplate $reportTemplate): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, ReportTemplate $reportTemplate): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, ReportTemplate $reportTemplate): bool
    {
        return false;
    }
}
