<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Locations\ProjectsRetireData as Retire;
use Illuminate\Console\Command;

/**
 * Y-18 slice 2 (D-92): move what has a successor and delete what was ruled
 * out, so `projects:retire-audit` reads zero. Dry run by default; `--apply`
 * writes. The dry run does the same work in a rolled-back transaction, so its
 * counts are exactly what a real run writes (wave4/AGENT.md §4).
 *
 * Dev 1 runs it on production after the backup, before the migrations.
 *
 * @deprecated Y-18 slice 3 deletes this command with the `projects` table.
 */
class ProjectsRetireData extends Command
{
    /**
     * @var string
     */
    protected $signature = 'projects:retire-data
        {--dry-run : Only report; the default when --apply is not given}
        {--apply : Write the changes}';

    /**
     * @var string
     */
    protected $description = 'Move or delete what is still attached to a project so the legacy columns can be dropped (Y-18)';

    public function handle(Retire $retire): int
    {
        $apply = (bool) $this->option('apply') && ! $this->option('dry-run');

        $this->components->info(__($apply ? 'projects.console.retire_data_applying' : 'projects.console.retire_data_dry_run'));

        $result = $retire->run($apply);

        $this->newLine();
        $this->components->twoColumnDetail(__('projects.console.retire_data_tasks'), (string) $result['tasks']['moved']);
        $this->components->twoColumnDetail(__('projects.console.retire_data_subjects'), (string) array_sum($result['subjects']['moved']));
        $this->components->twoColumnDetail(__('projects.console.retire_data_media'), "{$result['media']['moved']} / {$result['media']['deleted']} / {$result['media']['left_alone']}");
        $this->components->twoColumnDetail(__('projects.console.retire_data_assignments'), "{$result['assignments']['moved']} / {$result['assignments']['deleted']}");
        $this->components->twoColumnDetail(__('projects.console.retire_data_coverage'), (string) $result['meal_coverages']);

        $this->newLine();
        $this->line(__('projects.console.retire_data_orphans', [
            'tasks' => count($result['orphans']['tasks']),
            'ids' => $this->ids($result['orphans']['tasks']),
            'history' => $result['orphans']['history'],
            'projects' => $this->ids($result['orphans']['projects']),
        ]));
        $this->line(__('projects.console.retire_data_left_alone', ['ids' => $this->ids($result['left_alone'])]));

        return self::SUCCESS;
    }

    /**
     * @param  list<int>  $ids
     */
    private function ids(array $ids): string
    {
        return $ids === [] ? __('projects.console.retire_data_none') : implode(', ', $ids);
    }
}
