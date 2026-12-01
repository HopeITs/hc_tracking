<?php

declare(strict_types=1);

namespace App\Support\Locations;

use App\Models\Activity;
use App\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Y-18 slice 2 (D-92): takes `projects:retire-audit` to zero before a legacy
 * column is dropped. Everything with a successor is **moved**, because losing
 * it would be data loss the prompt never asked for; only what the developer
 * ruled out is deleted, and nothing is guessed (D-80).
 *
 * - **Tasks, notifications, activities, alert ledger**: re-pointed at the row
 *   `ProjectSuccessor` picks (D-94) by `TaskRowBackfill` and
 *   `StoredSubjectBackfill`, which this class reuses unchanged.
 * - **A project that no longer exists** has no successor, so its tasks and
 *   history are deleted and listed by id.
 * - **Files** go to the row their date picks, unless the row already holds a
 *   copy of the same stored file, in which case only the project's reference
 *   goes. No stored file is ever deleted: the rows are removed through the
 *   query builder, never through the model.
 * - **Assignments**: a superseded one is history and is deleted; a live one is
 *   moved to the row as its owner acknowledgement when the row's responsible
 *   is that employee, and deleted when it is stale.
 * - **Legacy coverage** scoped to a project with no place key is deleted
 *   (Y-14 kept it only for a rollback that Y-18 ends).
 *
 * A project that exists but no row carries, and a file with no row, are
 * reported and left alone: the audit stays above zero and a human decides.
 *
 * One transaction. A dry run does the same work and rolls it back, so its
 * counts are exactly what a real run writes (wave4/AGENT.md §4).
 *
 * @deprecated Y-18 slice 3 deletes this class with the `projects` table.
 */
final class ProjectsRetireData
{
    public function __construct(
        private ProjectSuccessor $successor,
        private TaskRowBackfill $tasks,
        private StoredSubjectBackfill $subjects,
    ) {}

    /**
     * @return array{
     *     tasks: array{tasks: int, moved: int, by_date: int, by_most_recent: int, subtasks_followed: int, unmapped: list<int>, projects_without_row: list<int>},
     *     subjects: array{moved: array<string, int>, rows: array<int, int>, unmapped: array<int, int>},
     *     orphans: array{tasks: list<int>, projects: list<int>, history: int},
     *     left_alone: list<int>,
     *     media: array{moved: int, deleted: int, left_alone: int},
     *     assignments: array{moved: int, deleted: int},
     *     meal_coverages: int,
     * }
     */
    public function run(bool $apply): array
    {
        DB::beginTransaction();

        try {
            $result = Activity::withoutRecording(function (): array {
                $tasks = $this->tasks->run(true);
                $subjects = $this->subjects->run(true);
                $orphans = $this->deleteOrphans();

                return [
                    'tasks' => $tasks,
                    'subjects' => $subjects,
                    'orphans' => $orphans,
                    'left_alone' => array_values(array_diff($tasks['unmapped'], $orphans['tasks'])),
                    'media' => $this->retireMedia(),
                    'assignments' => $this->retireAssignments(),
                    'meal_coverages' => $this->deleteLegacyCoverage(),
                ];
            });

            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return $result;
    }

    /**
     * Tasks and stored history whose project is gone: no row can carry them.
     *
     * @return array{tasks: list<int>, projects: list<int>, history: int}
     */
    private function deleteOrphans(): array
    {
        $gone = fn ($query) => $query->whereNotIn('subject_id', DB::table('projects')->select('id'));

        $taskIds = array_values(array_map('intval', DB::table('tasks')
            ->where('source_type', 'project')
            ->whereNotIn('source_id', DB::table('projects')->select('id'))
            ->orderBy('id')
            ->pluck('id')
            ->all()));

        $projectIds = DB::table('tasks')->whereIn('id', $taskIds)->pluck('source_id')->all();

        // Subtasks first, so a parent is never deleted under its child.
        foreach ([true, false] as $children) {
            Task::query()->whereIn('id', $taskIds)
                ->where(fn ($query) => $children ? $query->whereNotNull('parent_task_id') : $query->whereNull('parent_task_id'))
                ->get()
                ->each(fn (Task $task) => $task->delete());
        }

        $history = 0;
        $historyProjects = [];

        $orphanActivityIds = DB::table('activities')->where('subject_type', 'project')->whereNotNull('subject_id')
            ->where($gone)->pluck('id')->all();

        if ($orphanActivityIds !== []) {
            $history += DB::table('notifications')->whereIn('activity_id', $orphanActivityIds)->delete();
        }

        foreach (['notifications', 'activities', 'notification_alert_ledger'] as $table) {
            $rows = DB::table($table)->where('subject_type', 'project')->whereNotNull('subject_id')->where($gone);

            $historyProjects = array_merge($historyProjects, (clone $rows)->pluck('subject_id')->all());
            $history += (clone $rows)->count();
            $rows->delete();
        }

        $projects = array_values(array_unique(array_map('intval', array_merge($projectIds, $historyProjects))));
        sort($projects);

        return ['tasks' => $taskIds, 'projects' => $projects, 'history' => $history];
    }

    /**
     * @return array{moved: int, deleted: int, left_alone: int}
     */
    private function retireMedia(): array
    {
        $moved = $deleted = $leftAlone = 0;

        $files = DB::table('media')->where('mediable_type', 'project')->orderBy('id')->get(['id', 'mediable_id', 'disk', 'path', 'created_at']);

        foreach ($files as $file) {
            $twin = DB::table('media')
                ->where('mediable_type', 'proposal_location')
                ->where('disk', $file->disk)
                ->where('path', $file->path)
                ->exists();

            if ($twin) {
                DB::table('media')->where('id', $file->id)->delete();
                $deleted++;

                continue;
            }

            $row = $this->successor->rowFor((int) $file->mediable_id, $this->on($file->created_at));

            if ($row === null) {
                $leftAlone++;

                continue;
            }

            DB::table('media')->where('id', $file->id)->update(['mediable_type' => 'proposal_location', 'mediable_id' => $row->id]);
            $moved++;
        }

        return ['moved' => $moved, 'deleted' => $deleted, 'left_alone' => $leftAlone];
    }

    /**
     * @return array{moved: int, deleted: int}
     */
    private function retireAssignments(): array
    {
        $moved = $deleted = 0;

        $assignments = DB::table('assignments')->where('assignable_type', 'project')->orderBy('id')
            ->get(['id', 'assignable_id', 'employee_id', 'status', 'created_at']);

        foreach ($assignments as $assignment) {
            $row = $assignment->status === 'superseded'
                ? null
                : $this->successor->rowFor((int) $assignment->assignable_id, $this->on($assignment->created_at));

            $taken = $row !== null && DB::table('assignments')
                ->where('assignable_type', 'proposal_location')
                ->where('assignable_id', $row->id)
                ->where('field', 'responsible_employee_id')
                ->where('status', '!=', 'superseded')
                ->exists();

            if ($row === null || $taken || (int) $row->responsible_employee_id !== (int) $assignment->employee_id) {
                DB::table('assignments')->where('id', $assignment->id)->delete();
                $deleted++;

                continue;
            }

            DB::table('assignments')->where('id', $assignment->id)->update([
                'assignable_type' => 'proposal_location',
                'assignable_id' => $row->id,
                'field' => 'responsible_employee_id',
            ]);
            $moved++;
        }

        return ['moved' => $moved, 'deleted' => $deleted];
    }

    private function deleteLegacyCoverage(): int
    {
        return DB::table('meal_coverages')->whereNotNull('project_id')->whereNull('scope_key')->delete();
    }

    private function on(mixed $timestamp): ?CarbonImmutable
    {
        return $timestamp === null ? null : CarbonImmutable::parse($timestamp);
    }
}
