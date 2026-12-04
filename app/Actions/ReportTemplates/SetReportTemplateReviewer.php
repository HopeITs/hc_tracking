<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Actions\Cities\AssignMealCoverage;
use App\Enums\MealCoverageScope;
use App\Models\MealCoverageAssignment;
use App\Models\ReportTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Who reviews (validates) the monthly reports of a report template's place
 * ("Reviews it", Rami's notes, 2026-12-04). It is the place's own MEAL
 * officer (meal_coverages, scope place), written through AssignMealCoverage,
 * so validation, the template list and notices already follow it and it
 * replaces the governorate's officer (Admin → Cities) at this place only.
 * Null takes the place's own officer away, and the governorate's officer
 * reviews again.
 */
final class SetReportTemplateReviewer
{
    public function __construct(private AssignMealCoverage $assignMealCoverage) {}

    /**
     * Users who may review: they approve reports, have an employee and an
     * active account, and are not the General Manager (who never validates).
     *
     * @return Builder<User>
     */
    public static function eligible(): Builder
    {
        return User::permission('reports.approve')
            ->withActiveHrAccount()
            ->whereNotNull('employee_id')
            ->whereDoesntHave('roles', fn (Builder $role) => $role->where('name', 'General Manager'));
    }

    /**
     * @return bool whether the reviewer changed
     *
     * @throws ValidationException when the place is not complete or the user may not review
     */
    public function handle(ReportTemplate $template, ?int $userId): bool
    {
        Gate::authorize('manage', $template);

        $place = $template->place();

        if ($place->isUnset()) {
            throw ValidationException::withMessages(['reviewerUserId' => __('template_talk.people.reviewer_place_unset')]);
        }

        $current = MealCoverageAssignment::query()->where('scope_key', 'place:'.$place->key())->first();

        if ($userId === null) {
            $current?->delete();

            return $current !== null;
        }

        $employeeId = self::eligible()->whereKey($userId)->value('employee_id');

        if ($employeeId === null) {
            throw ValidationException::withMessages(['reviewerUserId' => __('template_talk.people.reviewer_not_allowed')]);
        }

        if ($current !== null && $current->employee_id === (int) $employeeId) {
            return false;
        }

        $this->assignMealCoverage->handle(MealCoverageScope::Place, [
            'city_id' => $template->city_id,
            'program_id' => $template->program_id,
            'center_id' => $template->center_id,
            'city_wide' => $template->city_wide,
        ], (int) $employeeId);

        return true;
    }
}
