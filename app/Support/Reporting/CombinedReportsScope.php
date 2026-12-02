<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Models\Program;
use App\Models\User;

/**
 * Which programs a viewer's combined reports (the monthly matrix) may show.
 * The MEAL Manager, MEAL, the General Manager, both Public Relations roles
 * and administrators see every program; anyone else who holds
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
}
