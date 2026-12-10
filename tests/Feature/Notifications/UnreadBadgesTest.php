<?php

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Models\Activity;
use App\Models\DonorProposal;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\Report;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use App\Notifications\UnreadSubjects;
use Illuminate\Support\Facades\Route;

function notifyAbout(User $user, string $module, string $type, int $id): void
{
    $user->notify(new AppNotification(new NotificationPayload(
        kind: NotificationKind::Action, module: $module, priority: NotificationPriority::Info,
        key: 'notifications.events.task.created', params: ['actor' => 'Sami', 'subject' => 'x'],
        subjectType: $type, subjectId: $id,
    )));
}

/**
 * The project pages went with the project removal (2026-12-09); their rows
 * below are listed for deletion, awaiting approval.
 */
function skipGoneProjectPage(string $route): void
{
    if (! Route::has($route)) {
        test()->markTestSkipped("Project removal (2026-12-09): [{$route}] is gone; listed for deletion, awaiting approval.");
    }
}

test('unread subjects are listed per type', function () {
    $user = Activity::withoutRecording(fn () => User::factory()->role('General Manager')->create());
    notifyAbout($user, 'tasks', 'task', 4);
    notifyAbout($user, 'tasks', 'task', 9);
    notifyAbout($user, 'locations', 'proposal_location', 4);

    expect(app(UnreadSubjects::class)->ids($user, 'task'))->toBe([4, 9])
        ->and(app(UnreadSubjects::class)->has($user, 'proposal_location', 4))->toBeTrue()
        ->and(app(UnreadSubjects::class)->has($user, 'proposal_location', 9))->toBeFalse();
});

test('list rows carry a dot only for records with unread notifications', function (string $route, string $type, Closure $make) {
    skipGoneProjectPage($route);
    $viewer = userWithRole('Super Admin');
    [$flagged, $quiet] = Activity::withoutRecording(fn () => [$make(), $make()]);
    notifyAbout($viewer, 'tasks', $type, $flagged->id);

    $this->actingAs($viewer)->get(route($route))
        ->assertSeeHtml('data-unread-dot="'.$type.'-'.$flagged->id.'"')
        ->assertDontSeeHtml('data-unread-dot="'.$type.'-'.$quiet->id.'"');
})->with([
    'tasks' => ['tasks.index', 'task', fn () => Task::factory()->create()],
    // Y-16 (D-93): the register lists places, so the dot is a place's.
    'projects' => ['projects.index', 'proposal_location', fn () => placeRowFrom([])],
    'proposals' => ['proposals.index', 'proposal', fn () => Proposal::factory()->create()],
]);

test('record headers carry the dot only while the record has unread notifications', function (string $route, string $type, Closure $make) {
    skipGoneProjectPage($route);
    $viewer = userWithRole('Super Admin');
    [$flagged, $quiet] = Activity::withoutRecording(fn () => [$make(), $make()]);
    notifyAbout($viewer, 'tasks', $type, $flagged->id);

    $this->actingAs($viewer)->get(route($route, $flagged))->assertSeeHtml('data-unread-dot');
    $this->actingAs($viewer)->get(route($route, $quiet))->assertDontSeeHtml('data-unread-dot');
})->with([
    'task' => ['tasks.show', 'task', fn () => Task::factory()->create()],
    'project' => ['projects.show', 'proposal_location', fn () => placeRowFrom([])],
    'report' => ['reports.show', 'report', fn () => Report::factory()->create()],
    'proposal' => ['proposals.show', 'proposal', fn () => Proposal::factory()->create()],
    'program' => ['programs.show', 'program', fn () => Program::factory()->create()],
    'funding agreement' => ['funding-agreements.show', 'donor_proposal', fn () => DonorProposal::factory()->create()],
]);
