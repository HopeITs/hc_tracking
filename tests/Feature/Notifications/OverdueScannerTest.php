<?php

use App\Enums\NotificationPriority;
use App\Models\Activity;
use App\Models\Program;
use App\Models\UserNotification;
use App\Notifications\Alerts\EscalationScanner;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\OverdueScanner;

/*
| These tests count days on a Monday-to-Friday week with a 5 working day
| report deadline; the site default is now Sunday to Thursday and 3 days.
*/
beforeEach(fn () => app(NotificationSettings::class)->save(['working_days' => [1, 2, 3, 4, 5], 'monthly_report_due_working_days' => 5]));

test('overdue fires on day one then every three working days', function () {
    $assignee = userWithRole('Managers', insertHrEmployee());
    overdueTaskFor($assignee, '2026-09-18'); // Friday

    expect(runScanner(OverdueScanner::class, '2026-09-21 09:00'))->toBe(1) // day 1 (Monday)
        ->and(runScanner(OverdueScanner::class, '2026-09-23 09:00'))->toBe(0) // day 3
        ->and(runScanner(OverdueScanner::class, '2026-09-24 09:00'))->toBe(1) // day 4
        ->and(runScanner(OverdueScanner::class, '2026-09-27 09:00'))->toBe(0) // Sunday
        ->and(runScanner(OverdueScanner::class, '2026-09-29 09:00'))->toBe(1); // day 7

    expect(UserNotification::query()->forUser($assignee)->pluck('priority')->unique()->all())->toBe([NotificationPriority::Important]);
});

test('an item due on a weekend starts its overdue count on the next working day', function () {
    $assignee = userWithRole('Managers', insertHrEmployee());
    overdueTaskFor($assignee, '2026-09-26'); // Saturday

    expect(runScanner(OverdueScanner::class, '2026-09-28 09:00'))->toBe(1);
    expect(sentencesFor($assignee)[0])->toContain('1 working day');
});

test('escalation reaches the program manager at five and the top roles at ten working days', function () {
    $managerEmployee = insertHrEmployee();
    $manager = userWithRole('Managers', $managerEmployee);
    $generalManager = userWithRole('General Manager');
    $program = Activity::withoutRecording(fn () => Program::factory()->create(['manager_id' => $managerEmployee]));
    overdueTaskFor(userWithRole('Managers', insertHrEmployee()), '2026-09-11', $program->id); // Friday

    expect(runScanner(EscalationScanner::class, '2026-09-17 09:00'))->toBe(0) // day 4
        ->and(runScanner(EscalationScanner::class, '2026-09-18 09:00'))->toBe(1) // day 5 → manager
        ->and(runScanner(EscalationScanner::class, '2026-09-25 09:00'))->toBeGreaterThanOrEqual(1); // day 10 → top

    expect(UserNotification::query()->forUser($manager)->sole()->priority)->toBe(NotificationPriority::Critical)
        ->and(UserNotification::query()->forUser($generalManager)->sole()->priority)->toBe(NotificationPriority::Critical);
});

test('escalations fire only inside their catch-up window, so old overdue work never floods managers', function () {
    $managerEmployee = insertHrEmployee();
    $manager = userWithRole('Managers', $managerEmployee);
    $generalManager = userWithRole('General Manager');
    $program = Activity::withoutRecording(fn () => Program::factory()->create(['manager_id' => $managerEmployee]));
    $assignees = [userWithRole('Managers', insertHrEmployee()), userWithRole('Managers', insertHrEmployee()), userWithRole('Managers', insertHrEmployee())];
    $tasks = [
        overdueTaskFor($assignees[0], '2026-09-11', $program->id), // day 7 on the 22nd: inside the 5–7 window
        overdueTaskFor($assignees[1], '2026-09-10', $program->id), // day 8: past the manager window, before the top one
        overdueTaskFor($assignees[2], '2026-06-01', $program->id), // months overdue before the first scan
    ];

    runScanner(EscalationScanner::class, '2026-09-22 09:00');
    runScanner(OverdueScanner::class, '2026-09-22 09:00');

    expect(UserNotification::query()->forUser($manager)->pluck('subject_id')->all())->toBe([$tasks[0]->id])
        ->and(UserNotification::query()->forUser($generalManager)->where('subject_type', 'task')->whereIn('subject_id', collect($tasks)->pluck('id'))->count())->toBe(0);

    foreach ($assignees as $assignee) {
        expect(UserNotification::query()->forUser($assignee)->where('data', 'like', '%alerts.overdue%')->count())->toBe(1);
    }
});
