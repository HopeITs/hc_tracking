<?php

use App\Enums\EventImportance;
use App\Enums\OversightMode;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\EventCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * Every key of contracts.md §15.2, in table order.
 *
 * @return list<string>
 */
function contractEventKeys(): array
{
    return [
        // A center of a proposal (project removal, 2026-12-09): only what still moves on it.
        'location.owner_acknowledged', 'location.owner_declined', 'location.period_changed', 'location.stopped', 'location.restarted', 'location.sectors_changed',
        'proposal.created', 'proposal.status_changed', 'proposal.review_requested', 'proposal.reviewer_added', 'proposal.reviewer_removed',
        'proposal.reviewer_seen', 'proposal.need_assessment_added', 'proposal.approved', 'proposal.approved_without_agreement',
        'proposal.on_hold_reminder', 'proposal.ending_with_funds.due', 'proposal.responsible_inactive', 'proposal.final_report_accepted', 'proposal.beneficiaries_changed', 'proposal.change_requested', 'proposal.change_reviewed', 'proposal.change_approved', 'proposal.change_rejected', 'proposal.concept_note_updated', 'proposal.targets_saved',
        'proposal.deleted', 'proposal.risk_attached', 'proposal.risk_detached', 'proposal.stage_tasks_created',
        'agreement.recorded', 'transfer.generated', 'transfer.received', 'transfer.late',
        'monthly_reports.generated', 'monthly_report.due', 'monthly_report.overdue', 'monthly_report.submitted', 'monthly_report.validated',
        'monthly_report.returned', 'monthly_report.officer_approved', 'monthly_report.returned_to_officer', 'monthly_report.note_added', 'monthly_report.reopen_requested', 'monthly_report.reopen_decided', 'monthly_report.reopen_escalated',
        'report_template.placement_pending', 'report_template.pending', 'report_template.confirmed', 'report_template.lines_added', 'report_template.changed', 'report_template.program_template_applied', 'report_template.change_requested', 'report_template.change_decided', 'report_template.commented',
        'donor_report.saved', 'donor_report.submitted', 'donor_report.due', 'donor_report.overdue',
        // W-04 (D-57): a donor requested from the proposal form, and the General Manager's decision.
        'donor.requested', 'donor.approved', 'donor.declined',
        // W-07 (D-59): a negotiation note recorded while a proposal is submitted.
        'proposal.negotiation_noted',
        // W-08 (D-60): an active proposal extended to a later end date.
        'proposal.extended',
        'department_task.created', 'department_task.due', 'department_task.overdue', 'department_task.delivered', 'department_task.returned',
        'library_indicator.created', 'library_indicator.updated', 'library_indicator.deactivated', 'library_indicator.reactivated',
        'meal_coverage.assigned', 'meal_coverage.responsible_changed', 'meal_coverage.place_assigned',
        'program.logframe_missing', 'annual_plan.missing', 'supervision.added', 'supervision.removed',
        // T07: a moved MEAL Manager slot tells both holders; registered by the owning task, not yet in §15.2 (Dev 3).
        'notification_settings.meal_manager_changed',
        'result.created', 'result.updated', 'result.deleted',
        // T31: the approval rebase of a proposal's plan; registered by the owning task, not yet in §15.2 (Dev 3).
        'proposal.plan_rebased',
        // Desk redesign: a person nudges whoever holds their work; user-approved, not yet in §15.2.
        'nudge.sent',
        // Task workflow: submitted for review / sent back with a note; user-approved 2026-10-27, not yet in §15.2.
        'task_review.submitted', 'task_review.sent_back',
        // W-34a (D-62): proposal location rows (counts only).
        'proposal.locations_changed',
        // Page review follow-up (6 Nov 2026): missing actual grant dates filled in after approval.
        'proposal.grant_dates_set',
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function saveEventOverrides(array $overrides): void
{
    app(NotificationSettings::class)->save(['event_overrides' => $overrides]);
}

test('the catalog holds exactly the contract keys, each once', function () {
    $expected = contractEventKeys();
    sort($expected);
    $keys = EventCatalog::keys();
    sort($keys);

    expect($keys)->toBe($expected)
        ->and(count(EventCatalog::keys()))->toBe(count(array_unique(EventCatalog::keys())));
});

test('every entry is fully described', function () {
    foreach (EventCatalog::all() as $key => $entry) {
        expect($entry['module'])->toBeString()->not->toBe('', $key)
            ->and($entry['importance'])->toBeInstanceOf(EventImportance::class)
            ->and($entry['direct'])->toBeIn(['module_map', 'listener', 'scanner'])
            ->and($entry['oversight'])->toBeInstanceOf(OversightMode::class)
            ->and($entry['critical'])->toBeBool();

        if ($entry['event'] !== null) {
            expect(class_exists($entry['event']))->toBeTrue($key);
        }
    }
});

test('importance, oversight and critical follow the contract', function () {
    $all = EventCatalog::all();
    $digest = array_keys(array_filter($all, fn (array $entry): bool => $entry['importance'] === EventImportance::Digest));
    $critical = array_keys(array_filter($all, fn (array $entry): bool => $entry['critical']));
    $none = array_keys(array_filter($all, fn (array $entry): bool => $entry['oversight'] === OversightMode::None));
    $management = array_keys(array_filter($all, fn (array $entry): bool => $entry['oversight'] === OversightMode::ManagementOnly));
    sort($digest);
    sort($critical);
    sort($none);
    sort($management);

    expect($digest)->toBe([
        'donor_report.saved', 'donor_report.submitted',
        'library_indicator.created', 'library_indicator.deactivated', 'library_indicator.reactivated', 'library_indicator.updated',
        'location.sectors_changed',
        'meal_coverage.assigned', 'meal_coverage.place_assigned', 'meal_coverage.responsible_changed',
        'program.logframe_missing',
        'proposal.concept_note_updated', 'proposal.created', 'proposal.deleted', 'proposal.grant_dates_set', 'proposal.locations_changed', 'proposal.need_assessment_added', 'proposal.negotiation_noted',
        'proposal.reviewer_removed', 'proposal.reviewer_seen', 'proposal.risk_attached', 'proposal.risk_detached', 'proposal.stage_tasks_created', 'proposal.targets_saved',
        'result.created', 'result.deleted', 'result.updated',
        'supervision.added', 'supervision.removed',
    ])
        ->and($critical)->toBe([
            'department_task.returned', 'monthly_report.reopen_decided', 'monthly_report.reopen_escalated', 'monthly_report.returned', 'monthly_report.returned_to_officer',
            'proposal.approved', 'proposal.change_requested', 'proposal.status_changed',
        ])
        ->and($management)->toBe(['transfer.generated', 'transfer.late', 'transfer.received'])
        ->and($none)->toBe(['department_task.created', 'department_task.delivered', 'department_task.due', 'department_task.returned', 'donor.approved', 'donor.declined', 'donor.requested', 'monthly_report.officer_approved', 'monthly_report.returned_to_officer', 'nudge.sent', 'proposal.plan_rebased',
            'report_template.change_decided', 'report_template.change_requested', 'report_template.changed', 'report_template.commented', 'report_template.program_template_applied',
            'task_review.sent_back', 'task_review.submitted']);
});

test('every key has a title and a body in English and Arabic', function () {
    foreach (EventCatalog::keys() as $key) {
        foreach (['en', 'ar'] as $locale) {
            foreach (['title', 'body'] as $part) {
                $line = "notifications.events.{$key}.{$part}";

                expect(Lang::has($line, $locale, false))->toBeTrue("{$line} ({$locale})")
                    ->and(__($line, [], $locale))->toBeString();
            }
        }
    }
});

test('effective merges the admin overrides into the definition', function () {
    saveEventOverrides([
        'location.stopped' => ['importance' => 'digest', 'oversight_roles' => ['Financial', 'Super Admin']],
        'location.restarted' => ['enabled' => false],
        'location.period_changed' => ['importance' => 'loud'],
    ]);
    $catalog = app(EventCatalog::class);

    expect($catalog->effective('location.stopped'))
        ->toMatchArray(['importance' => EventImportance::Digest, 'enabled' => true, 'oversight_roles' => ['Financial'], 'module' => 'locations'])
        ->and($catalog->effective('location.restarted')['enabled'])->toBeFalse()
        ->and($catalog->effective('location.period_changed')['importance'])->toBe(EventImportance::Immediate)
        ->and($catalog->effective('location.owner_declined'))->toMatchArray(['enabled' => true, 'oversight_roles' => []]);
});

test('an unknown key has no definition', function () {
    saveEventOverrides(['made.up' => ['enabled' => false]]);

    expect(app(EventCatalog::class)->effective('made.up'))->toBeNull()
        ->and(EventCatalog::has('made.up'))->toBeFalse()
        ->and(EventCatalog::has('location.stopped'))->toBeTrue()
        ->and(EventCatalog::has('project.closed'))->toBeFalse();
});

test('an activity event finds its catalog key', function () {
    expect(EventCatalog::keyForActivity('library_indicator.created'))->toBe('library_indicator.created')
        ->and(EventCatalog::keyForActivity('donor_proposal.created'))->toBe('agreement.recorded')
        ->and(EventCatalog::keyForActivity('task.created'))->toBeNull();
});

test('the retired project keys leave the catalog but keep their history labels', function (string $key) {
    expect(EventCatalog::has($key))->toBeFalse()
        ->and(EventCatalog::keyForActivity($key))->toBeNull();

    foreach (['en', 'ar'] as $locale) {
        expect(Lang::has("notifications.events.{$key}.title", $locale, false))->toBeTrue("{$key} ({$locale})");
    }
})->with(['proposal.project_linked', 'proposal.project_unlinked', 'meal_coverage.project_assigned']);

test('the cleanup migration drops the retired keys from the stored overrides and keeps the rest', function () {
    DB::table('notification_settings')->updateOrInsert(['key' => 'event_overrides'], [
        'value' => json_encode([
            'proposal.project_linked' => ['enabled' => false],
            'meal_coverage.project_assigned' => ['importance' => 'immediate'],
            'proposal.created' => ['importance' => 'immediate'],
        ]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $migration = require database_path('migrations/2026_12_10_100100_retire_project_event_overrides.php');

    $migration->up();
    $migration->up();

    expect(json_decode((string) DB::table('notification_settings')->where('key', 'event_overrides')->value('value'), true))
        ->toBe(['proposal.created' => ['importance' => 'immediate']]);
});
