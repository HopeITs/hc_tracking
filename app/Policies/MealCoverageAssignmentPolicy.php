<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Support\MealCoverage;

/**
 * MEAL coverage is assigned by holders of meal-coverage.manage who also hold
 * the MEAL Manager slot (contracts §8, §12.3), or by a Super Admin; while the
 * slot is vacant, by any MEAL role holder, the rule MonthlyReportPolicy uses
 * for the MEAL Manager step (user, 2026-12-04: Super Admins saw no Assign
 * button, and a vacant slot left nobody able to assign). Everyone may read it.
 */
class MealCoverageAssignmentPolicy
{
    /**
     * Determine whether the user can assign or change MEAL officers.
     */
    public function manage(User $user): bool
    {
        if (! $user->can('meal-coverage.manage')) {
            return false;
        }

        if ($user->hasRole('Super Admin')) {
            return true;
        }

        $manager = MealCoverage::mealManagerEmployeeId();

        return $manager === null
            ? $user->hasRole('MEAL')
            : $user->employee_id !== null && $user->employee_id === $manager;
    }
}
