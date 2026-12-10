<?php

declare(strict_types=1);

namespace App\Support\Desk;

use App\Enums\TaskStatus;
use App\Models\Scopes\TaskVisibilityScope;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\User;
use App\Support\SupervisionMap;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who belongs to someone's team on the Desk (user decision 2026-10-27): the
 * people they supervise (SupervisionMap: HR direct reports plus local
 * supervisions), the people on their centers (assignees of open tasks on
 * centers they are responsible for or whose program they manage, and of
 * open tasks they created) and their HR department. Each person is listed
 * once, under the closest tie: report, then center, then department. An administrator's
 * team is every linked employee. The viewer is never on their own team.
 */
final class TeamScope
{
    public const string Report = 'report';

    public const string Center = 'center';

    public const string Department = 'department';

    public const string Everyone = 'everyone';

    /**
     * More open tasks than this and a person reads as Overloaded.
     */
    public const int OverloadedAbove = 8;

    /**
     * How loaded a person reads: free (nothing open), overloaded (any task
     * late, or more than OverloadedAbove open), else busy.
     */
    public static function load(int $open, int $overdue): string
    {
        return match (true) {
            $open === 0 => 'free',
            $overdue > 0 || $open > self::OverloadedAbove => 'overloaded',
            default => 'busy',
        };
    }

    /**
     * @return array<int, string> employee id => relation
     */
    public static function for(User $user): array
    {
        $self = $user->employee_id;

        if ($user->isAdministrator()) {
            $ids = User::query()->whereNotNull('employee_id')->pluck('employee_id')->map(fn (mixed $id): int => (int) $id)->all();

            return self::without(array_fill_keys($ids, self::Everyone), $self);
        }

        if ($self === null) {
            return [];
        }

        $team = array_fill_keys(SupervisionMap::superviseesOf($self), self::Report);
        $team += array_fill_keys(self::centerPeople($user), self::Center);
        $team += array_fill_keys($user->departmentEmployeeIds(), self::Department);

        return self::without($team, $self);
    }

    /**
     * Assignees of open tasks on the user's places or created by the user.
     * Reads past TaskVisibilityScope: being on a team is about who works
     * together, not about which tasks the viewer may open.
     *
     * @return list<int>
     */
    private static function centerPeople(User $user): array
    {
        $locationIds = $user->ownedLocationIds();

        $tasks = Task::query()
            ->withoutGlobalScope(TaskVisibilityScope::class)
            ->select('id')
            ->where('status', '!=', TaskStatus::Done)
            ->where(fn (Builder $query) => $query
                ->where('created_by', $user->id)
                ->when($locationIds !== [], fn (Builder $query) => $query
                    ->orWhere(fn (Builder $query) => $query->where('source_type', 'proposal_location')->whereIn('source_id', $locationIds))));

        return array_values(array_unique(TaskAssignee::query()
            ->whereIn('task_id', $tasks)
            ->pluck('employee_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all()));
    }

    /**
     * @param  array<int, string>  $team
     * @return array<int, string>
     */
    private static function without(array $team, ?int $self): array
    {
        unset($team[$self ?? 0], $team[0]);

        return $team;
    }
}
