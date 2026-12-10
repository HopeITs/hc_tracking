<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Project removal (spec 2026-12-09 §6.1): the stored `project.*` keys of a
| center become `location.*` (`project.closed` → `location.stopped`), and
| its module `projects` becomes `locations`, wherever history and settings
| keep them.
*/

function renameProjectEventKeys(): Migration
{
    return require collect(glob(database_path('migrations/2026_12_09_*_rename_project_event_keys.php')))->sole();
}

/**
 * @param  array<string, mixed>  $data
 */
function storeNotification(User $user, string $module, array $data): string
{
    $id = (string) Str::uuid();

    DB::table('notifications')->insert([
        'id' => $id,
        'type' => 'App\\Notifications\\AppNotification',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id,
        'data' => json_encode($data),
        'module' => $module,
        'kind' => 'action',
        'subject_type' => 'proposal_location',
        'subject_id' => test()->center->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

/**
 * @return array<string, mixed>
 */
function storedData(string $id): array
{
    return json_decode((string) DB::table('notifications')->where('id', $id)->value('data'), true);
}

/**
 * @return array<string, mixed>
 */
function storedOverrides(): array
{
    return json_decode((string) DB::table('notification_settings')->where('key', 'event_overrides')->value('value'), true);
}

beforeEach(function () {
    $this->user = userWithRole('Team Member');
    $this->center = placeRowFrom([], 'active');

    $activity = fn (string $event, string $module): int => DB::table('activities')->insertGetId([
        'subject_type' => 'proposal_location', 'subject_id' => $this->center->id, 'module' => $module, 'event' => $event,
        'changes' => '{}', 'properties' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->ownerChanged = $activity('project.owner_changed', 'projects');
    $this->closed = $activity('project.closed', 'projects');
    $this->task = $activity('task.created', 'tasks');

    $this->assigned = storeNotification($this->user, 'projects', [
        'key' => 'notifications.events.project.owner_changed_you',
        'params' => ['actor' => 'Sami', 'subject' => 'Winter Support'],
        'actions' => [['type' => 'assignment.acknowledge'], ['type' => 'project.reassign']],
    ]);
    $this->alert = storeNotification($this->user, 'projects', [
        'key' => 'notifications.alerts.responsible_inactive.project',
        'params' => ['subject' => 'Winter Support', 'person' => 'Lina'],
    ]);
    $this->digest = storeNotification($this->user, 'system', [
        'key' => 'notifications.digests.monthly.summary',
        'params' => [
            'counts' => ['event_counts' => ['project.closed' => 2, 'proposal.created' => 1]],
            'sections' => ['digest_sections' => ['projects_started' => 1, 'indicators_off_track' => 0]],
        ],
    ]);

    DB::table('notification_mutes')->insert(['user_id' => $this->user->id, 'module' => 'projects', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('notification_settings')->updateOrInsert(['key' => 'event_overrides'], [
        'value' => json_encode(['project.closed' => ['enabled' => false], 'proposal.created' => ['importance' => 'immediate']]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
});

test('up gives every stored center key its new name and leaves the rest alone', function () {
    renameProjectEventKeys()->up();

    expect(DB::table('activities')->whereIn('id', [$this->ownerChanged, $this->closed, $this->task])->orderBy('id')->get(['event', 'module'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([
            ['event' => 'location.owner_changed', 'module' => 'locations'],
            ['event' => 'location.stopped', 'module' => 'locations'],
            ['event' => 'task.created', 'module' => 'tasks'],
        ])
        ->and(DB::table('notifications')->where('id', $this->assigned)->value('module'))->toBe('locations')
        ->and(storedData($this->assigned))->toEqual([
            'key' => 'notifications.events.location.owner_changed_you',
            'params' => ['actor' => 'Sami', 'subject' => 'Winter Support'],
            'actions' => [['type' => 'assignment.acknowledge'], ['type' => 'location.reassign']],
        ])
        ->and(storedData($this->alert)['key'])->toBe('notifications.alerts.responsible_inactive.location')
        ->and(storedData($this->digest)['params'])->toEqual([
            'counts' => ['event_counts' => ['location.stopped' => 2, 'proposal.created' => 1]],
            'sections' => ['digest_sections' => ['centers_started' => 1, 'indicators_off_track' => 0]],
        ])
        ->and(DB::table('notification_mutes')->where('user_id', $this->user->id)->pluck('module')->all())->toBe(['locations'])
        ->and(storedOverrides())->toEqual(['location.stopped' => ['enabled' => false], 'proposal.created' => ['importance' => 'immediate']]);
});

test('a renamed history entry reads with its center label', function () {
    renameProjectEventKeys()->up();

    expect(__(storedData($this->assigned)['key'], ['actor' => 'Sami', 'subject' => 'Winter Support']))
        ->toBe('Sami made you the owner of “Winter Support”');
});

test('running it again changes nothing more', function () {
    renameProjectEventKeys()->up();
    $after = [DB::table('activities')->orderBy('id')->pluck('event')->all(), storedData($this->digest), storedOverrides()];

    renameProjectEventKeys()->up();

    expect([DB::table('activities')->orderBy('id')->pluck('event')->all(), storedData($this->digest), storedOverrides()])->toEqual($after);
});

test('down puts the old names back', function () {
    $before = [
        DB::table('activities')->orderBy('id')->get(['event', 'module'])->all(),
        DB::table('notifications')->orderBy('id')->pluck('module', 'id')->all(),
        storedData($this->assigned), storedData($this->alert), storedData($this->digest),
        DB::table('notification_mutes')->pluck('module')->all(),
        storedOverrides(),
    ];

    renameProjectEventKeys()->up();
    renameProjectEventKeys()->down();

    expect([
        DB::table('activities')->orderBy('id')->get(['event', 'module'])->all(),
        DB::table('notifications')->orderBy('id')->pluck('module', 'id')->all(),
        storedData($this->assigned), storedData($this->alert), storedData($this->digest),
        DB::table('notification_mutes')->pluck('module')->all(),
        storedOverrides(),
    ])->toEqual($before);
});

test('a person who already muted the new name keeps a single mute', function () {
    DB::table('notification_mutes')->insert(['user_id' => $this->user->id, 'module' => 'locations', 'created_at' => now(), 'updated_at' => now()]);

    renameProjectEventKeys()->up();

    expect(DB::table('notification_mutes')->where('user_id', $this->user->id)->pluck('module')->all())->toBe(['locations']);
});
