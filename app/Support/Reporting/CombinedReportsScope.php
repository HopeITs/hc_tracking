<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Enums\MealCoverageScope;
use App\Models\MealCoverageAssignment;
use App\Models\Program;
use App\Models\User;

/**
 * Which programs and places a viewer's combined reports (the monthly matrix)
 * may show. The MEAL Manager, the General Manager, both Public Relations
 * roles, administrators and MEAL staff without a governorate or place see
 * every program; a MEAL officer (a MEAL role holder assigned a governorate or
 * place) sees only the places they cover (2026-12-09); anyone else who holds
 * `reports.combined` (a program manager) sees only the programs where
 * `programs.manager_id` is their own employee.
 */
final class CombinedReportsScope
{
    /** Roles that see every program. */
    private const UNLIMITED_ROLES = ['General Manager', 'MEAL', 'Public Relations Manager', 'Public Relations'];

    /**
     * The program ids the user is limited to; null when they are not limited.
     *
     * @return list<int>|null
     */
    public static function programIdsFor(?User $user): ?array
    {
        if ($user === null) {
            return [];
        }

        if ($user->isAdministrator() || $user->holdsMealManagerSlot() || $user->hasAnyRole(self::UNLIMITED_ROLES)) {
            return null;
        }

        if ($user->employee_id === null) {
            return [];
        }

        return array_values(Program::query()->where('manager_id', $user->employee_id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * Whether the viewer is a MEAL officer whose combined reports keep only
     * the places they cover (MealCoverage, the same coverage as their
     * approval queue and "My places"): a MEAL role holder with a governorate
     * or place assigned, who is not the MEAL Manager slot holder, an
     * administrator, the General Manager or Public Relations.
     */
    public static function coveredPlacesOnly(?User $user): bool
    {
        if ($user === null || $user->employee_id === null || ! $user->hasRole('MEAL')) {
            return false;
        }

        if ($user->isAdministrator() || $user->holdsMealManagerSlot() || $user->hasAnyRole(['General Manager', 'Public Relations Manager', 'Public Relations'])) {
            return false;
        }

        return MealCoverageAssignment::query()
            ->whereIn('scope_type', [MealCoverageScope::City, MealCoverageScope::Place])
            ->where('employee_id', $user->employee_id)
            ->exists();
    }
}
