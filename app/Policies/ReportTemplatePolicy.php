<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\TemplateDirectory;

/**
 * A report template is built by the MEAL Manager alone (R1); everyone else
 * reads their part. Who may read it is TemplateDirectory::visibleTo; the
 * program manager may comment on it and a center manager at its place may
 * ask for a change. Nobody else writes.
 */
class ReportTemplatePolicy
{
    /**
     * Determine whether the user can see the template: holders of
     * report-templates.view for the places and programs they answer for, and
     * everything for the MEAL Manager, General Manager and Public Relations.
     * Whoever fills it (a stored filler, or a location responsible at its
     * place) and whoever the MEAL Manager added as "Reads only" or "Comments
     * only" read it without the permission: they are told about its changes.
     */
    public function view(User $user, ReportTemplate $reportTemplate): bool
    {
        return $this->viewsWithPermission($user, $reportTemplate)
            || TemplateDirectory::filledBy($user)->whereKey($reportTemplate->id)->exists()
            || TemplateDirectory::watchedBy($user)->whereKey($reportTemplate->id)->exists();
    }

    /**
     * Determine whether the user can start a new report template (the
     * wizard): the MEAL Manager alone.
     */
    public function create(User $user): bool
    {
        return self::buildsTemplates($user);
    }

    /**
     * Determine whether the user can edit, confirm or retire the template's
     * lines and questions: the MEAL Manager slot holder (or Super Admin) who
     * holds report-templates.manage. MEAL officers cannot.
     */
    public function manage(User $user, ReportTemplate $reportTemplate): bool
    {
        return self::buildsTemplates($user);
    }

    /**
     * Determine whether the user can comment on the template: the manager of
     * its program, a "Comments only" person, or whoever manages it.
     */
    public function comment(User $user, ReportTemplate $reportTemplate): bool
    {
        if ($this->manage($user, $reportTemplate) || TemplateDirectory::commentsOn($user, $reportTemplate)) {
            return true;
        }

        return $user->employee_id !== null
            && Program::query()->whereKey($reportTemplate->program_id)->where('manager_id', $user->employee_id)->exists();
    }

    /**
     * Determine whether the user can ask the MEAL Manager for a change: a
     * location responsible (the center manager) at the template's place who
     * also holds report-templates.view. Reading it as a filler alone does
     * not open the request form.
     */
    public function requestChange(User $user, ReportTemplate $reportTemplate): bool
    {
        return $this->viewsWithPermission($user, $reportTemplate)
            && $user->employee_id !== null
            && in_array($user->employee_id, app(MonthlyReportPreparers::class)->responsibleEmployeeIds($reportTemplate), true);
    }

    /**
     * Whether the user reads the template through report-templates.view.
     */
    private function viewsWithPermission(User $user, ReportTemplate $reportTemplate): bool
    {
        return $user->can('report-templates.view')
            && TemplateDirectory::visibleTo($user)->whereKey($reportTemplate->id)->exists();
    }

    /**
     * Whether the user may build templates and decide placements: holds
     * report-templates.manage and is the MEAL Manager slot holder; Super
     * Admin passes like every sibling MEAL policy.
     */
    public static function buildsTemplates(User $user): bool
    {
        return $user->can('report-templates.manage')
            && ($user->holdsMealManagerSlot() || $user->hasRole('Super Admin'));
    }

    /**
     * Templates are never deleted; the project's cascade removes them.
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
