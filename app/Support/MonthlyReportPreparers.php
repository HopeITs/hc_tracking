<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who prepares a template's monthly report (contracts §13.1 item 9, D-84):
 * the `responsible_employee_id` of a location row of one of the template's
 * proposals at the template's place, or a supervisor of such a responsible.
 *
 * "At the template's place" = a row of the same city and program that names
 * the template's center, or is `city_wide` when the template is (D-88). For
 * a template whose center is not set (D-82), every row of its proposals in
 * that city and program counts, so a migrated report always has a preparer.
 * This deliberately does not use ReportPlace::equals(), which equals nothing
 * for an unset place. A joined template may have several responsibles; any
 * of them (and any of their supervisors) prepares.
 *
 * The template's stored fillers (report_template_fillers, main and others)
 * prepare too, and fill while the report is a draft. Only the main filler
 * sends it (Task 2.5); a template with no stored main filler keeps the old
 * rule, so any preparer may send it and existing templates never get stuck.
 * A filler must hold every FillerPermissions entry; a stored main filler who
 * lacks one counts as none, so the fallback applies again.
 */
final class MonthlyReportPreparers
{
    /**
     * What a filler needs to fill and send the monthly report.
     *
     * @var list<string>
     */
    public const array FillerPermissions = ['reports.create', 'reports.update'];

    /**
     * The resolved main filler per template id for this request (the service
     * is scoped), so the policy and the action bar share one lookup.
     *
     * @var array<int, User|null>
     */
    private array $mainFillers = [];

    /**
     * The responsible employees of the template's rows at its place.
     *
     * @return list<int>
     */
    public function responsibleEmployeeIds(ReportTemplate $template): array
    {
        return $this->responsiblesByTemplate([$template])[$template->id] ?? [];
    }

    /**
     * The same, for many templates in a fixed number of queries.
     *
     * @param  iterable<ReportTemplate>  $templates
     * @return array<int, list<int>> template id => responsible employee ids
     */
    public function responsiblesByTemplate(iterable $templates): array
    {
        $templates = collect($templates)->keyBy('id');

        if ($templates->isEmpty()) {
            return [];
        }

        $links = DB::table('proposal_report_template')
            ->whereIn('report_template_id', $templates->keys()->all())
            ->get(['report_template_id', 'proposal_id']);

        $rows = ProposalLocation::query()
            ->with('centers')
            ->whereIn('proposal_id', $links->pluck('proposal_id')->unique()->values()->all())
            ->whereNotNull('responsible_employee_id')
            ->get(['id', 'proposal_id', 'city_id', 'program_id', 'city_wide', 'responsible_employee_id']);

        $result = [];

        foreach ($templates as $id => $template) {
            $place = $template->place();
            $proposalIds = $links->where('report_template_id', $id)->pluck('proposal_id')->map(fn (mixed $value): int => (int) $value)->all();

            $result[$id] = array_values($rows
                ->filter(fn (ProposalLocation $row): bool => in_array($row->proposal_id, $proposalIds, true)
                    && $row->city_id === $place->cityId
                    && $row->program_id === $place->programId
                    && match (true) {
                        $place->cityWide => $row->city_wide,
                        $place->centerId !== null => $row->centers->contains('center_id', $place->centerId),
                        default => true,
                    })
                ->pluck('responsible_employee_id')
                ->map(fn (mixed $value): int => (int) $value)
                ->unique()
                ->sort()
                ->all());
        }

        return $result;
    }

    /**
     * The templates the user is on the preparer side of: a responsible of a
     * row at the template's place, or a supervisor of one. What "My
     * reports" lists. A fixed number of queries.
     *
     * @return list<int>
     */
    public function templateIdsFor(User $user): array
    {
        $employees = $user->employee_id === null ? [] : [$user->employee_id, ...SupervisionMap::superviseesOf($user->employee_id)];
        $proposalIds = $employees === [] ? [] : ProposalLocation::query()
            ->whereIn('responsible_employee_id', $employees)
            ->distinct()
            ->pluck('proposal_id')
            ->all();

        $fillerTemplateIds = ReportTemplateFiller::query()->where('user_id', $user->id)->pluck('report_template_id')->all();

        if ($proposalIds === [] && $fillerTemplateIds === []) {
            return [];
        }

        $templates = ReportTemplate::query()
            ->where(fn ($query) => $query
                ->whereIn('id', DB::table('proposal_report_template')->whereIn('proposal_id', $proposalIds)->select('report_template_id'))
                ->orWhereIn('id', $fillerTemplateIds))
            ->orderBy('id')
            ->get(['id', 'city_id', 'program_id', 'center_id', 'city_wide']);

        $responsibles = $this->responsiblesByTemplate($templates);

        return array_values(array_map(
            fn (ReportTemplate $template): int => $template->id,
            array_filter($templates->all(), fn (ReportTemplate $template): bool => in_array($template->id, $fillerTemplateIds, true)
                || array_intersect($responsibles[$template->id] ?? [], $employees) !== []),
        ));
    }

    /**
     * Whether the user is on the preparer side of the template: one of its
     * responsibles, or a supervisor of one. Permissions are checked by the
     * policy.
     */
    public function isPreparer(User $user, ReportTemplate $template): bool
    {
        return $this->isFiller($user, $template)
            || $this->isPreparerAmong($user, $this->responsibleEmployeeIds($template));
    }

    /**
     * Whether the user is one of the template's stored fillers (main or not).
     */
    public function isFiller(User $user, ReportTemplate $template): bool
    {
        return ReportTemplateFiller::query()
            ->where('report_template_id', $template->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Whether the user may press Send on the template's report: its main
     * filler. Without a stored main filler any preparer may (fallback).
     */
    public function mayPressSend(User $user, ReportTemplate $template): bool
    {
        $mainFillerId = $this->mainFillerId($template);

        return $mainFillerId === null || $mainFillerId === $user->id;
    }

    /**
     * The template's stored main filler while they still have an active HR
     * account and may write reports (the checks that limit who can be picked
     * as a filler); null when none is stored, or theirs is inactive, deleted
     * or lacks a FillerPermissions entry, so the fallback applies and the
     * template never gets stuck.
     */
    public function mainFiller(ReportTemplate $template, bool $fresh = false): ?User
    {
        if (! $fresh && array_key_exists($template->id, $this->mainFillers)) {
            return $this->mainFillers[$template->id];
        }

        return $this->mainFillers[$template->id] = self::whereMayFill(User::query())
            ->withActiveHrAccount()
            ->whereNotNull('employee_id')
            ->whereIn('users.id', ReportTemplateFiller::query()
                ->select('user_id')
                ->where('report_template_id', $template->id)
                ->where('is_main', true))
            ->first();
    }

    /**
     * Narrow a user query to the people who may fill a monthly report: they
     * hold every FillerPermissions entry, through a role or directly.
     *
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    public static function whereMayFill(Builder $users): Builder
    {
        foreach (self::FillerPermissions as $permission) {
            $users->where(fn (Builder $holder) => $holder
                ->whereHas('permissions', fn (Builder $direct) => $direct->where('name', $permission))
                ->orWhereHas('roles.permissions', fn (Builder $throughRole) => $throughRole->where('name', $permission)));
        }

        return $users;
    }

    /**
     * Whether the user may fill a monthly report (every FillerPermissions entry).
     */
    public static function mayFill(User $user): bool
    {
        foreach (self::FillerPermissions as $permission) {
            if (! $user->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The user id of the template's active stored main filler, or null.
     */
    public function mainFillerId(ReportTemplate $template): ?int
    {
        return $this->mainFiller($template)?->id;
    }

    /**
     * The same check over responsibles already read (responsiblesByTemplate()).
     *
     * @param  list<int>  $responsibles
     */
    public function isPreparerAmong(User $user, array $responsibles): bool
    {
        if ($user->employee_id === null || $responsibles === []) {
            return false;
        }

        if (in_array($user->employee_id, $responsibles, true)) {
            return true;
        }

        foreach (SupervisionMap::supervisorsOf($responsibles) as $supervisors) {
            if (in_array($user->employee_id, $supervisors, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the template has a center and none of its responsibles sits at
     * it in HR now. A warning only, never a refusal (replaces the owner check).
     */
    public function centerMismatch(ReportTemplate $template): bool
    {
        if ($template->center_id === null) {
            return false;
        }

        $responsibles = $this->responsibleEmployeeIds($template);

        if ($responsibles === []) {
            return false;
        }

        foreach ($responsibles as $employeeId) {
            $centerId = EmployeeProfile::for($employeeId)['center_id'] ?? null;

            if ($centerId === null || $centerId === $template->center_id) {
                return false;
            }
        }

        return true;
    }
}
