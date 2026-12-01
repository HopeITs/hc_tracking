<?php

namespace Database\Seeders;

use App\Enums\MediaCollection;
use App\Models\Media;
use App\Models\ProposalLocation;
use App\Models\Risk;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\TaskAttachment;
use App\Models\User;
use Database\Seeders\Concerns\PicksHrRecords;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * The delivery layer: risks, tasks, task updates and attachments.
 *
 * Depends on DemoDeliverySeeder.
 */
class DeliverySeeder extends Seeder
{
    use PicksHrRecords;

    /**
     * Seed the delivery tables.
     */
    public function run(): void
    {
        $users = User::query()->get();
        $employeeIds = $this->hrEmployeeIds();

        // Y-18: the places are location rows, of one proposal each.
        ProposalLocation::query()->each(function (ProposalLocation $project) use ($users, $employeeIds): void {
            Risk::factory(2)->onRow($project)->create();

            Risk::factory()->onRow($project)->happened()->create();

            $this->seedMedia($project, $users);

            $this->seedTasks($project, $users, $employeeIds);
        });
    }

    /**
     * Attach a project's paperwork.
     *
     * These rows carry no file on disk: no cloud driver is installed and
     * storage/app is empty, so the paths describe files that do not exist yet.
     * The UI renders them as metadata and emits no download link.
     *
     * @param  Collection<int, User>  $users
     */
    protected function seedMedia(ProposalLocation $project, Collection $users): void
    {
        foreach ([MediaCollection::Proposal, MediaCollection::Agreement, MediaCollection::Photo] as $collection) {
            Media::factory()->inCollection($collection)->create([
                'mediable_type' => 'proposal_location',
                'mediable_id' => $project->id,
                'uploaded_by' => $users->random()->id,
            ]);
        }
    }

    /**
     * Seed a small board of tasks on a funded project.
     *
     * @param  Collection<int, User>  $users
     * @param  Collection<int, int>  $employeeIds
     */
    protected function seedTasks(ProposalLocation $project, $users, Collection $employeeIds): void
    {
        $assignee = TaskAssignee::factory()->state(fn (): array => ['employee_id' => $employeeIds->random()]);

        $open = Task::factory(2)->has($assignee, 'taskAssignees')->create([
            'source_type' => 'proposal_location',
            'source_id' => $project->id,
            'created_by' => fn (): int => $users->random()->id,
        ]);

        $done = Task::factory()->completed()->has($assignee, 'taskAssignees')->create([
            'source_type' => 'proposal_location',
            'source_id' => $project->id,
            'created_by' => $users->random()->id,
        ]);

        foreach ($open->push($done) as $task) {
            TaskAttachment::factory()->create([
                'task_id' => $task->id,
            ]);
        }
    }
}
