<?php

use App\Enums\NotificationPriority;
use App\Models\Activity;
use App\Models\AnnualPlan;
use App\Models\Program;
use App\Models\ScheduleBaseline;
use App\Models\Strategy;
use App\Models\UserNotification;

test('approving a place is key, deleting it is critical', function () {
    $generalManager = userWithRole('General Manager');
    $superAdmin = userWithRole('Super Admin');
    $row = placeRowFrom(['name' => 'Winter Support']);

    // Y-18: the `project.*` events are recorded on the location row.
    $this->actingAs(userWithRole('Managers'));
    $row->recordActivity('project.approved');
    $this->travel(6)->minutes();
    $row->recordActivity('project.deleted');

    $priorities = UserNotification::query()->forUser($generalManager)->orderBy('created_at')->pluck('priority')->all();

    expect($priorities)->toBe([NotificationPriority::Important, NotificationPriority::Critical])
        ->and(sentencesFor($superAdmin))->toHaveCount(2);
})->skip('Project removal (2026-12-09): a center is no longer approved or deleted on its own; listed for deletion, awaiting approval.');

test('a new center responsible is told, and the schedule baseline is recorded on the center', function () {
    $ownerEmployee = insertHrEmployee();
    $owner = userWithRole('Managers', $ownerEmployee);
    $row = placeRowFrom(['name' => 'Winter Support']);

    $this->actingAs(userWithRole('Managers'));
    $row->update(['responsible_employee_id' => $ownerEmployee]);
    ScheduleBaseline::query()->create(['proposal_location_id' => $row->id, 'name' => 'Baseline 1']);

    expect(Activity::query()->where('subject_type', 'proposal_location')->orderBy('id')->pluck('event')->all())
        ->toBe(['location.owner_changed', 'location.baseline_saved'])
        ->and(sentencesFor($owner))->toHaveCount(1)
        ->and(sentencesFor($owner)[0])->toEndWith('made you the owner of “Winter Support” and 1 more update');
});

test('program and annual plan managers hear about a manager change', function () {
    $employee = insertHrEmployee();
    $manager = userWithRole('Managers', $employee);
    [$program, $plan] = Activity::withoutRecording(function (): array {
        $program = Program::factory()->unassigned()->create();

        return [$program, AnnualPlan::factory()->create(['program_id' => $program->id])];
    });

    $this->actingAs(userWithRole('Managers'));
    $program->update(['manager_id' => $employee]);
    $plan->update(['manager_id' => $employee]);

    expect(UserNotification::query()->forUser($manager)->pluck('module')->sort()->values()->all())->toBe(['annual-plans', 'programs']);
});

test('strategies are watched by managers', function () {
    $watcher = userWithRole('Managers');
    $strategy = Activity::withoutRecording(fn () => Strategy::factory()->create(['name' => 'Country Strategy', 'start_year' => 2025, 'end_year' => 2029]));

    $this->actingAs(userWithRole('Managers'));
    $strategy->update(['end_year' => 2030]);

    expect(sentencesFor($watcher))->toBe([Activity::query()->sole()->actor->name.' updated the strategy “Country Strategy”']);
});
