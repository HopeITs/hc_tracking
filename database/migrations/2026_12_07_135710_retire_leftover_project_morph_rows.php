<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Morph columns that may still name a project, as [table, type column, id column].
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const array MOVABLE = [
        ['tasks', 'source_type', 'source_id'],
        ['activities', 'subject_type', 'subject_id'],
        ['notifications', 'subject_type', 'subject_id'],
        ['media', 'mediable_type', 'mediable_id'],
    ];

    /**
     * Y-18 follow-up (D-92, D-94): `project` left the morph map with the
     * `projects` table, so any row still typed `project` throws
     * ClassMorphViolationException wherever its relation is loaded (the desk
     * agenda loads every task's source). `projects:retire-data` was meant to
     * clear these rows before slice 3, but slice 3 deleted the command, so a
     * database that pulled both at once never ran it.
     *
     * With `projects` gone, `project_redirects` is the only project → row map
     * left. A task, activity, notification or file whose project has a
     * redirect moves to that row; the rest has no successor and is deleted,
     * as `projects:retire-data` deleted what had none. Alert-ledger entries
     * and owner acknowledgements are always deleted: the ledger only stops an
     * alert repeating, and a row's acknowledgement is for its own responsible.
     * Deleting a file row removes the reference only; the stored file stays.
     *
     * Self-contained: no application class, and a no-op on a database with
     * nothing typed `project`.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $rowOfProject = Schema::hasTable('project_redirects')
                ? DB::table('project_redirects')->pluck('proposal_location_id', 'project_id')->all()
                : [];

            foreach (self::MOVABLE as [$table, $typeColumn, $idColumn]) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                foreach ($rowOfProject as $projectId => $rowId) {
                    DB::table($table)
                        ->where($typeColumn, 'project')
                        ->where($idColumn, $projectId)
                        ->update([$typeColumn => 'proposal_location', $idColumn => $rowId]);
                }
            }

            $this->deleteStrandedTasks();

            foreach ([
                'notifications' => 'subject_type',
                'activities' => 'subject_type',
                'media' => 'mediable_type',
                'notification_alert_ledger' => 'subject_type',
                'assignments' => 'assignable_type',
            ] as $table => $typeColumn) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where($typeColumn, 'project')->delete();
                }
            }
        });
    }

    /**
     * Nothing to restore: the moved rows are right on any release from Y-18
     * on, and the deleted ones are in the backup taken before the Y-18 deploy.
     */
    public function down(): void
    {
        //
    }

    /**
     * `tasks.parent_task_id` restricts on delete, so a subtask that stays
     * loses its parent link first.
     */
    private function deleteStrandedTasks(): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }

        $taskIds = DB::table('tasks')->where('source_type', 'project')->pluck('id')->all();

        if ($taskIds === []) {
            return;
        }

        DB::table('tasks')->whereIn('parent_task_id', $taskIds)->update(['parent_task_id' => null]);
        DB::table('tasks')->whereIn('id', $taskIds)->delete();
    }
};
