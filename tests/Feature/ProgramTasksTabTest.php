<?php

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Enums\TaskKind;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\DonorReport;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use Livewire\Livewire;

/**
 * A program with one center, and a manager who may do everything on its
 * tasks.
 *
 * @return array{program: Program, center: ProposalLocation, manager: User, employeeId: int}
 */
function programTaskSetup(): array
{
    $employeeId = insertHrEmployee();
    $program = Program::factory()->create();
    // Y-16 (D-93): a task hangs off a place of the program.
    $center = placeRowFrom(['program_id' => $program->id, 'name' => 'Wells Project']);

    return [
        'program' => $program,
        'center' => $center,
        'manager' => userWithRole('General Manager', $employeeId),
        'employeeId' => $employeeId,
    ];
}

function centerTask(ProposalLocation $center, array $attributes = []): Task
{
    return Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $center->id, ...$attributes]);
}

test('the stat cards count and filter the tasks, and search reaches every task', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center, ['title' => 'Late pump order', 'due_date' => now()->subDays(3)]);
    centerTask($center, ['title' => 'Future survey', 'due_date' => now()->addMonth()]);
    centerTask($center, ['title' => 'Finished report', 'status' => TaskStatus::Done]);

    $page = Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSee(['Late pump order', 'Future survey'])
        ->assertDontSee('Finished report')
        ->assertSee('3 d late');

    $page->call('pickTaskFilter', 'overdue')
        ->assertSet('taskFilter', 'overdue')
        ->assertSee('Late pump order')
        ->assertDontSee('Future survey');

    $page->call('pickTaskFilter', 'overdue')->assertSet('taskFilter', 'open');

    $page->set('taskSearch', 'finished')
        ->assertSee('Finished report')
        ->assertDontSee('Late pump order');
});

test('the tasks can be grouped by due date and by assignee', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center, ['due_date' => now()->subDay()]);
    centerTask($center, ['due_date' => null]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->set('taskGroupBy', 'due')
        ->assertSeeHtmlInOrder(['data-task-bucket="overdue"', 'data-task-bucket="none"'])
        ->set('taskGroupBy', 'assignee')
        ->assertSeeHtml('data-task-bucket="employee-')
        ->set('taskGroupBy', 'nonsense')
        ->assertSet('taskGroupBy', 'center');
});

test('an old link to a project bucket opens that center bucket', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center, ['title' => 'Bookmarked task']);

    Livewire::withQueryParams(['group' => 'project', 'in' => 'project-'.$center->id])
        ->actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSet('taskGroupBy', 'center')
        ->assertSet('taskBucket', 'center-'.$center->id)
        ->assertSeeHtml('data-task-pane="center-'.$center->id.'"')
        ->assertSee('Bookmarked task');
});

test('a task is re-prioritised, moved to another status and completed from the row', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $task = centerTask($center);
    $other = centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('setProgramTaskPriority', $task->id, 'high')
        ->call('setProgramTaskStatus', $other->id, TaskStatus::InProgress->value)
        ->call('setProgramTaskStatus', $task->id, TaskStatus::Done->value);

    expect($task->fresh()->priority)->toBe(TaskPriority::High)
        ->and($task->fresh()->status)->toBe(TaskStatus::Done)
        ->and($other->fresh()->status)->toBe(TaskStatus::InProgress);
});

test('only the task creator moves its due date', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $own = centerTask($center, ['created_by' => $manager->id]);
    $someoneElses = centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('rescheduleProgramTask', $own->id, '2027-03-01')
        ->call('rescheduleProgramTask', $someoneElses->id, '2027-03-01');

    expect($own->fresh()->due_date->toDateString())->toBe('2027-03-01')
        ->and($someoneElses->fresh()->due_date)->toBeNull();
});

test('assignees are added and removed, down to none', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager, 'employeeId' => $employeeId] = programTaskSetup();
    $task = centerTask($center);
    $firstAssignee = $task->taskAssignees()->value('employee_id');

    $page = Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('togglePickedAssignee', $task->id, $employeeId);

    expect($task->taskAssignees()->pluck('employee_id')->all())->toContain($employeeId);

    $page->call('togglePickedAssignee', $task->id, $firstAssignee);

    expect($task->taskAssignees()->pluck('employee_id')->all())->toBe([$employeeId]);

    $page->call('togglePickedAssignee', $task->id, $employeeId);

    expect($task->taskAssignees()->count())->toBe(0);
});

test('a group adds a task unassigned when its author has no HR employee', function () {
    ['program' => $program, 'center' => $center] = programTaskSetup();
    $author = userWithRole('General Manager', null);

    Livewire::actingAs($author)
        ->test('pages::programs.show', ['program' => $program])
        ->call('addProgramTask', 'Find a volunteer', 'location:'.$center->id);

    expect(Task::query()->where('title', 'Find a volunteer')->sole()->taskAssignees()->count())->toBe(0);
});

test('a task is deleted from the row unless it still has subtasks', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $parent = centerTask($center);
    centerTask($center, ['parent_task_id' => $parent->id]);
    $lone = centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('deleteProgramTask', $parent->id)
        ->call('deleteProgramTask', $lone->id);

    expect(Task::query()->find($parent->id))->not->toBeNull()
        ->and(Task::query()->find($lone->id))->toBeNull();
});

test('a group adds a task assigned to its author and a row adds a subtask', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager, 'employeeId' => $employeeId] = programTaskSetup();
    $parent = centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('addProgramTask', 'Buy spare parts', 'location:'.$center->id)
        ->call('addProgramSubtask', $parent->id, 'Call the supplier');

    $added = Task::query()->where('title', 'Buy spare parts')->firstOrFail();
    $subtask = Task::query()->where('title', 'Call the supplier')->firstOrFail();

    expect($added->only(['source_type', 'source_id']))->toBe(['source_type' => 'proposal_location', 'source_id' => $center->id])
        ->and($added->taskAssignees()->pluck('employee_id')->all())->toBe([$employeeId])
        ->and($subtask->parent_task_id)->toBe($parent->id)
        ->and($subtask->taskAssignees()->pluck('employee_id')->all())->toBe($parent->taskAssignees()->pluck('employee_id')->all());
});

test('a task of another program is never touched from this page', function () {
    ['program' => $program, 'manager' => $manager] = programTaskSetup();
    $elsewhere = centerTask(placeRowFrom());

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('setProgramTaskPriority', $elsewhere->id, 'high')
        ->call('deleteProgramTask', $elsewhere->id);

    expect($elsewhere->fresh())->not->toBeNull()
        ->and($elsewhere->fresh()->priority)->not->toBe(TaskPriority::High);
});

test('a user without task rights cannot change a task and sees no edit controls', function () {
    ['program' => $program, 'center' => $center] = programTaskSetup();
    $task = centerTask($center);
    $viewer = userWithRole('Team Member');

    Livewire::actingAs($viewer)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertDontSeeHtml('data-test="task-status-trigger-'.$task->id.'"')
        ->assertDontSeeHtml('data-test="task-priority-trigger-'.$task->id.'"')
        ->call('setProgramTaskPriority', $task->id, 'high')
        ->call('deleteProgramTask', $task->id);

    expect($task->fresh())->not->toBeNull()
        ->and($task->fresh()->priority)->not->toBe(TaskPriority::High);
});

test('a read-only viewer sees the tasks but no add button or add line', function () {
    ['program' => $program, 'center' => $center] = programTaskSetup();
    centerTask($center, ['title' => 'Order the pumps']);
    $reader = User::factory()->create();
    $reader->givePermissionTo('programs.view');
    expect($reader->can('create', Task::class))->toBeFalse();

    Livewire::actingAs($reader)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSee('Order the pumps')
        ->assertDontSeeHtml('data-test="add-program-task-button"')
        ->assertDontSeeHtml('data-task-add=');
});

test('the task list shows seven tasks a page', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    foreach (range(1, 12) as $day) {
        centerTask($center, ['title' => sprintf('Paged task %02d', $day), 'due_date' => now()->addDays($day)]);
    }

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSee(['Paged task 01', 'Paged task 07', '1 of 2'])
        ->assertDontSee('Paged task 08')
        ->call('goToTaskPage', 2)
        ->assertSee(['Paged task 08', 'Paged task 12'])
        ->assertDontSee('Paged task 01')
        ->call('pickTaskFilter', 'week')
        ->assertSet('taskPage', 1);
});

test('each line of the side list shows one task count, flagged when some are past due', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $calm = placeRowFrom(['program_id' => $program->id]);
    centerTask($center, ['due_date' => now()->subDay()]);
    centerTask($center, ['due_date' => now()->addWeek()]);
    centerTask($calm, ['due_date' => now()->addWeek()]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('title="2 tasks · 1 past due"')
        ->assertSeeHtml('class="dk-ptk-rail-n dk-num dk-bad"')
        ->assertSeeHtml('title="1 task"');
});

test('a subtask shows a remove button and is removed from its parent', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $parent = centerTask($center);
    $subtask = centerTask($center, ['parent_task_id' => $parent->id, 'created_by' => $manager->id]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-test="subtask-remove-'.$subtask->id.'"')
        ->call('deleteProgramTask', $subtask->id);

    expect(Task::query()->find($subtask->id))->toBeNull()
        ->and(Task::query()->find($parent->id))->not->toBeNull();
});

test('a task row shows no progress percentage', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center, ['title' => 'Half-typed task', 'progress_percentage' => 47]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSee('Half-typed task')
        ->assertDontSee('47%')
        ->assertDontSeeHtml('dk-ptk-prog');
});

test('an empty subtask field closes on blur, on a click elsewhere and on Esc', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $parent = centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-subtask-add="'.$parent->id.'"')
        ->assertSeeHtml('@click.outside="stopSubtask()"')
        ->assertSeeHtml('@blur="stopSubtask()" @keydown.escape="title = \'\'; stopSubtask()" data-subtask-input="'.$parent->id.'"');
});

test('the grouping pills carry no visible "Group by" label', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('aria-label="Group by"')
        ->assertDontSeeHtml('dk-ptk-seg-l');
});

test('a task row shows one assignee by photo and name, several by up to three photos and a count', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $solo = centerTask($center, ['title' => 'Solo task']);
    $solo->taskAssignees()->delete();
    $solo->taskAssignees()->create(['employee_id' => insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Solo')]);
    $crowd = centerTask($center, ['title' => 'Crowd task']);
    $crowd->taskAssignees()->delete();
    foreach (['Ali', 'Bea', 'Cem', 'Dina'] as $firstName) {
        $crowd->taskAssignees()->create(['employee_id' => insertHrEmployee(firstNameEn: $firstName, lastNameEn: 'Crowd')]);
    }

    $html = Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->html();

    $crowdCell = str($html)->after('data-test="task-assignee-trigger-'.$crowd->id.'"')->before('dk-ptk-prio')->toString();
    $soloCell = str($html)->after('data-test="task-assignee-trigger-'.$solo->id.'"')->before('dk-ptk-prio')->toString();

    expect($soloCell)->toContain('<span class="dk-ptk-who-n">Lina Solo</span>')
        ->and(substr_count($crowdCell, 'class="dk-ptk-who-p"'))->toBe(3)
        ->and($crowdCell)->toContain('+1')
        ->and($crowdCell)->not->toContain('dk-ptk-who-n');
});

test('the × on an assignee photo takes that person off the task', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $task = centerTask($center);
    $assignee = $task->taskAssignees()->value('employee_id');

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-test="task-assignee-remove-'.$task->id.'-'.$assignee.'"')
        ->assertSeeHtml('data-tip="Remove assignee"')
        ->call('removeProgramTaskAssignee', $task->id, $assignee)
        ->assertDontSeeHtml('data-test="task-assignee-remove-'.$task->id.'-'.$assignee.'"');

    expect($task->taskAssignees()->count())->toBe(0);
});

test('a single page of a person\'s tasks has no footer line under it', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager, 'employeeId' => $employeeId] = programTaskSetup();
    $task = centerTask($center);
    $task->taskAssignees()->delete();
    $task->taskAssignees()->create(['employee_id' => $employeeId]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('class="dk-ptk-foot"')
        ->set('taskGroupBy', 'assignee')
        ->call('pickTaskBucket', 'employee-'.$employeeId)
        ->assertDontSeeHtml('class="dk-ptk-foot"');
});

test('a report task row carries the Report badge and opens its report, as on the Tasks page', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $report = DonorReport::factory()->create();
    $task = centerTask($center, ['kind' => TaskKind::Report, 'reportable_type' => 'donor_report', 'reportable_id' => $report->id]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-test="report-task-chip"')
        ->assertSeeHtml('href="'.route('donor-reports.show', $report->id).'"');
});

test('a task row carries the unread dot only while the task has unread notifications', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $flagged = centerTask($center);
    $quiet = centerTask($center);
    $manager->notify(new AppNotification(new NotificationPayload(
        kind: NotificationKind::Action, module: 'tasks', priority: NotificationPriority::Info,
        key: 'notifications.events.task.created', params: ['actor' => 'Sami', 'subject' => 'x'],
        subjectType: 'task', subjectId: $flagged->id,
    )));

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-unread-dot="task-'.$flagged->id.'"')
        ->assertDontSeeHtml('data-unread-dot="task-'.$quiet->id.'"');
});

test('the task menu carries the Desk scope so its icons keep their line style', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('class="dk-scope dk-ptk-menu"')
        ->assertSee('This cannot be undone.');
});

test('a task starts a subtask from the + beside its title, not from the ⋯ menu', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $parent = centerTask($center);
    $subtask = centerTask($center, ['parent_task_id' => $parent->id]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-test="task-add-subtask-'.$parent->id.'"')
        ->assertDontSeeHtml('data-test="task-add-subtask-'.$subtask->id.'"')
        ->assertDontSeeHtml('data-test="task-more-subtask"');
});

test('a task title line shows its subtask count and the hover buttons the viewer may use', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $parent = centerTask($center);
    centerTask($center, ['parent_task_id' => $parent->id]);
    centerTask($center, ['parent_task_id' => $parent->id]);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertSeeHtml('data-task-subtasks="'.$parent->id.'"')
        ->assertSeeHtml('data-test="task-subtask-count-'.$parent->id.'"')
        ->assertSeeHtml('data-test="task-rename-'.$parent->id.'"');
});

test('a task is renamed in place, and a blank name is ignored', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $task = centerTask($center, ['title' => 'Old name']);

    $page = Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('renameProgramTask', $task->id, '   ');

    expect($task->fresh()->title)->toBe('Old name');

    $page->call('renameProgramTask', $task->id, '  New name  ');

    expect($task->fresh()->title)->toBe('New name');
});

test('someone who cannot edit a task cannot rename it', function () {
    ['program' => $program, 'center' => $center] = programTaskSetup();
    $task = centerTask($center, ['title' => 'Kept name']);

    Livewire::actingAs(User::factory()->create())
        ->test('pages::programs.show', ['program' => $program])
        ->call('renameProgramTask', $task->id, 'Taken over');

    expect($task->fresh()->title)->toBe('Kept name');
});

test('the task menu no longer offers to move a task', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    centerTask($center);

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->assertDontSeeHtml('data-test="task-more-move"')
        ->assertDontSeeHtml('data-move-target=');
});

test('the Add task dialog shows where the task goes, starting on the center being viewed', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();

    Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->set('tab', 'tasks')
        ->call('pickTaskBucket', 'center-'.$center->id)
        ->call('openAddTaskModal')
        ->assertSet('newTaskTarget', 'location:'.$center->id)
        ->assertSeeHtml('data-test="new-program-task-goes-to"')
        ->set('newTaskTitle', 'Order spare pumps')
        ->call('addTask')
        ->assertHasNoErrors();

    expect(Task::query()->where('title', 'Order spare pumps')->sole()->only(['source_type', 'source_id']))
        ->toBe(['source_type' => 'proposal_location', 'source_id' => $center->id]);
});

test('the Add task dialog sends the task to the picked center, and never outside the program', function () {
    ['program' => $program, 'center' => $center, 'manager' => $manager] = programTaskSetup();
    $foreignCenter = placeRowFrom();

    $page = Livewire::actingAs($manager)
        ->test('pages::programs.show', ['program' => $program])
        ->call('openAddTaskModal')
        ->assertSet('newTaskTarget', 'program')
        ->set('newTaskTitle', 'Test the pumps')
        ->set('newTaskTarget', 'location:'.$foreignCenter->id)
        ->call('addTask')
        ->assertHasErrors(['newTaskTarget']);

    expect(Task::query()->where('title', 'Test the pumps')->exists())->toBeFalse();

    $page->set('newTaskTarget', 'location:'.$center->id)
        ->call('addTask')
        ->assertHasNoErrors();

    expect(Task::query()->where('title', 'Test the pumps')->sole()->only(['source_type', 'source_id']))
        ->toBe(['source_type' => 'proposal_location', 'source_id' => $center->id]);
});
