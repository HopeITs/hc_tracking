<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\ReportTemplateWatcher;
use App\Models\User;
use App\Notifications\EmployeeRecipients;
use App\Support\MealCoverage;
use App\Support\MonthlyReportPreparers;
use App\Support\Slots;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Spatie\Permission\Models\Role;

/**
 * Who sees, fills and hears about a report template, found by its place and
 * its proposals, never through `project_id`.
 */
final class TemplateDirectory
{
    /** Roles that see every template. */
    private const array SeeAllRoles = ['Super Admin', 'General Manager', 'Public Relations Manager', 'Public Relations'];

    /**
     * The templates a user may see: all for the MEAL Manager, the General
     * Manager and the Public Relations roles; otherwise the places a MEAL
     * officer covers, the places the user is a location responsible at, and
     * the templates of a program the user manages.
     *
     * @return Builder<ReportTemplate>
     */
    public static function visibleTo(User $user): Builder
    {
        $query = ReportTemplate::query();

        if ($user->holdsMealManagerSlot() || $user->hasAnyRole(self::SeeAllRoles)) {
            return $query;
        }

        $employeeId = $user->employee_id;

        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($user, $employeeId): void {
            if ($user->hasRole('MEAL')) {
                $visible->orWhere(fn (Builder $covered) => MealCoverage::scopeCoveredBy($covered, $employeeId));
            }

            $visible->orWhereIn('report_templates.program_id', Program::query()->where('manager_id', $employeeId)->select('id'));
            $visible->orWhereIn('report_templates.id', self::watchedIdsOf($user));
            self::orFilledBy($visible, $user, $employeeId);
        });
    }

    /**
     * The templates the user fills: a stored filler of it, or a location
     * responsible at its place. These people are told about the template
     * (notifiablesOf), so they may read it even without report-templates.view.
     *
     * @return Builder<ReportTemplate>
     */
    public static function filledBy(User $user): Builder
    {
        $query = ReportTemplate::query();

        if ($user->employee_id === null) {
            return $query->whereIn('report_templates.id', ReportTemplateFiller::query()->where('user_id', $user->id)->select('report_template_id'));
        }

        return $query->where(fn (Builder $filled) => self::orFilledBy($filled, $user, $user->employee_id));
    }

    /**
     * The templates the MEAL Manager added the user to as "Reads only" or
     * "Comments only" (report_template_watchers). They are told about the
     * template, so they may read it even without report-templates.view.
     *
     * @return Builder<ReportTemplate>
     */
    public static function watchedBy(User $user): Builder
    {
        return ReportTemplate::query()->whereIn('report_templates.id', self::watchedIdsOf($user));
    }

    /**
     * Whether the user may write in the template's comments as a "Comments
     * only" person.
     */
    public static function commentsOn(User $user, ReportTemplate $template): bool
    {
        return ReportTemplateWatcher::query()->where('report_template_id', $template->id)->where('user_id', $user->id)->where('can_comment', true)->exists();
    }

    /**
     * @return Builder<ReportTemplateWatcher>
     */
    private static function watchedIdsOf(User $user): Builder
    {
        return ReportTemplateWatcher::query()->where('user_id', $user->id)->select('report_template_id');
    }

    /**
     * Add the stored-filler and location-responsible branches to an OR group.
     *
     * @param  Builder<ReportTemplate>  $query
     */
    private static function orFilledBy(Builder $query, User $user, int $employeeId): void
    {
        $query->orWhereIn('report_templates.id', ReportTemplateFiller::query()->where('user_id', $user->id)->select('report_template_id'));
        $query->orWhereExists(fn (QueryBuilder $row) => self::locationResponsibleAt($row, $employeeId));
    }

    /**
     * The people who fill the template's monthly report: the fillers the
     * MEAL Manager stored, the main one first; with none stored, the location
     * responsibles at its place.
     *
     * @return Collection<int, User>
     */
    public static function fillersOf(ReportTemplate $template): Collection
    {
        $stored = ReportTemplateFiller::query()
            ->where('report_template_id', $template->id)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->pluck('user_id');

        if ($stored->isEmpty()) {
            return self::usersOfEmployees(app(MonthlyReportPreparers::class)->responsibleEmployeeIds($template));
        }

        $users = User::query()->whereIn('id', $stored->all())->get()->keyBy('id');

        return new Collection($stored->map(fn (int $id): ?User => $users->get($id))->filter()->values()->all());
    }

    /**
     * Who is told when the template is confirmed or changed (Q7): the center
     * manager (main first), every filler, the program manager, the
     * governorate MEAL officer, public relations, the MEAL Manager and the
     * people added as "Reads only" or "Comments only". Each user once.
     *
     * The stored fillers come first (the main one leading), then the place's
     * responsibles by lowest employee id.
     *
     * @return Collection<int, User>
     */
    public static function notifiablesOf(ReportTemplate $template): Collection
    {
        $managerId = Program::query()->whereKey($template->program_id)->value('manager_id');
        $employeeIds = array_values(array_filter([
            ...app(MonthlyReportPreparers::class)->responsibleEmployeeIds($template),
            $managerId === null ? null : (int) $managerId,
            MealCoverage::responsibleForPlace($template->place()),
            Slots::holderOf('meal_manager'),
        ], fn (?int $id): bool => $id !== null));

        $users = [];

        $watchers = User::query()->whereIn('id', ReportTemplateWatcher::query()->where('report_template_id', $template->id)->select('user_id'))->orderBy('users.id')->get();

        foreach ([...self::fillersOf($template), ...self::usersOfEmployees($employeeIds), ...self::publicRelationsUsers(), ...$watchers] as $user) {
            $users[$user->id] ??= $user;
        }

        return new Collection(array_values($users));
    }

    /**
     * Users behind the employees, in the order the employees are given.
     *
     * @param  list<int>  $employeeIds
     * @return Collection<int, User>
     */
    private static function usersOfEmployees(array $employeeIds): Collection
    {
        $userIdByEmployee = app(EmployeeRecipients::class)->usersFor($employeeIds);
        $users = User::query()->whereIn('id', array_values($userIdByEmployee))->get()->keyBy('id');
        $ordered = [];

        foreach (array_unique($employeeIds) as $employeeId) {
            $user = $users->get($userIdByEmployee[$employeeId] ?? 0);

            if ($user !== null) {
                $ordered[$user->id] = $user;
            }
        }

        return new Collection(array_values($ordered));
    }

    /**
     * The Public Relations Manager users, or the Public Relations users when
     * the manager role has none.
     *
     * @return list<User>
     */
    private static function publicRelationsUsers(): array
    {
        foreach (['Public Relations Manager', 'Public Relations'] as $roleName) {
            if (! Role::query()->where('name', $roleName)->exists()) {
                continue;
            }

            $users = User::role($roleName)->orderBy('users.id')->get();

            if ($users->isNotEmpty()) {
                return array_values($users->all());
            }
        }

        return [];
    }

    /**
     * A location row of one of the template's proposals at its place whose
     * responsible is the employee (the rule of MonthlyReportPreparers).
     */
    private static function locationResponsibleAt(QueryBuilder $row, int $employeeId): void
    {
        $row->selectRaw('1')
            ->from('proposal_report_template as link')
            ->join('proposal_locations as location', 'location.proposal_id', '=', 'link.proposal_id')
            ->whereColumn('link.report_template_id', 'report_templates.id')
            ->whereColumn('location.city_id', 'report_templates.city_id')
            ->whereColumn('location.program_id', 'report_templates.program_id')
            ->where('location.responsible_employee_id', $employeeId)
            ->where(fn (QueryBuilder $place) => $place
                ->where(fn (QueryBuilder $fieldWork) => $fieldWork->where('report_templates.city_wide', true)->where('location.city_wide', true))
                ->orWhere(fn (QueryBuilder $center) => $center->where('report_templates.city_wide', false)->whereNotNull('report_templates.center_id')
                    ->whereExists(fn (QueryBuilder $centers) => $centers->selectRaw('1')->from('proposal_location_centers as at_center')
                        ->whereColumn('at_center.proposal_location_id', 'location.id')
                        ->whereColumn('at_center.center_id', 'report_templates.center_id')))
                ->orWhere(fn (QueryBuilder $unset) => $unset->where('report_templates.city_wide', false)->whereNull('report_templates.center_id')));
    }
}
