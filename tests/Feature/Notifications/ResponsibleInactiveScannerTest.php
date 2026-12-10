<?php

use App\Models\Activity;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\Alerts\ResponsibleInactiveScanner;
use App\Notifications\QuickActions;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;

/*
| W-35 (D-62): work still named after someone who has left HR asks to be
| reassigned — once per person per record, and quiet again afterwards.
|
| The records are the centers of proposals (location rows).
*/

const RESPONSIBLE_INACTIVE_KEY = 'notifications.alerts.responsible_inactive.location';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->prManager = userWithRole('Public Relations Manager');
    $this->teamMember = userWithRole('Team Member');
    $this->travelTo('2026-11-05 09:00:00');
});

/**
 * A running center whose responsible employee has left, or has not (Y-16,
 * D-93); extra attributes close it (a stop date, an ended proposal).
 *
 * @param  array<string, mixed>  $attributes
 */
function centerOwnedBy(int $employeeId, array $attributes = []): ProposalLocation
{
    return Activity::withoutRecording(fn (): ProposalLocation => placeRowFrom([
        'name' => 'Winter Shelter Aleppo',
        'user_id' => $employeeId,
        ...$attributes,
    ], 'active'));
}

function scanResponsible(): int
{
    return app(ResponsibleInactiveScanner::class)->scan(CarbonImmutable::now());
}

/**
 * @return list<int>
 */
function responsibleRecipients(ProposalLocation $row): array
{
    $ids = UserNotification::query()
        ->where('data->key', RESPONSIBLE_INACTIVE_KEY)
        ->where('subject_type', 'proposal_location')
        ->where('subject_id', $row->id)
        ->pluck('notifiable_id')
        ->map(fn (int|string $id): int => (int) $id)
        ->unique()
        ->all();
    sort($ids);

    return array_values($ids);
}

test('an open center whose responsible has left HR asks to be reassigned', function () {
    $center = centerOwnedBy(insertHrEmployee(isActive: false));

    expect(scanResponsible())->toBeGreaterThan(0)
        ->and(responsibleRecipients($center))->toBe([$this->prManager->id]);
});

test('a center whose responsible is still active says nothing', function () {
    centerOwnedBy(insertHrEmployee());

    expect(scanResponsible())->toBe(0);
});

test('a center that is not open says nothing', function (array $attributes) {
    centerOwnedBy(insertHrEmployee(isActive: false), $attributes);

    expect(scanResponsible())->toBe(0);
})->with([
    'stopped' => [['stopped_on' => '2026-10-01', 'stopped_reason' => 'Closed by HR']],
    'ended with its proposal' => [['start_date' => '2026-01-01', 'end_date' => '2026-10-31']],
]);

test('it is said once per person, not once per scan', function () {
    centerOwnedBy(insertHrEmployee(isActive: false));

    expect(scanResponsible())->toBeGreaterThan(0)
        ->and(scanResponsible())->toBe(0);
});

test('reassigning to another person who has also left asks again', function () {
    $center = centerOwnedBy(insertHrEmployee(isActive: false));
    scanResponsible();

    Activity::withoutRecording(fn () => $center->forceFill(['responsible_employee_id' => insertHrEmployee(isActive: false)])->save());

    expect(scanResponsible())->toBeGreaterThan(0);
});

test('reassigning to someone who is here goes quiet', function () {
    $center = centerOwnedBy(insertHrEmployee(isActive: false));
    scanResponsible();

    Activity::withoutRecording(fn () => $center->forceFill(['responsible_employee_id' => insertHrEmployee()])->save());

    expect(scanResponsible())->toBe(0);
});

test('the sentence names the center and the person, in both languages', function () {
    centerOwnedBy(insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Haddad', firstNameAr: 'لينا', lastNameAr: 'حداد', isActive: false));

    scanResponsible();

    $sentence = sentencesFor($this->prManager)[0] ?? '';

    expect($sentence)->not->toBe('')
        ->and($sentence)->toContain('Winter Shelter Aleppo')
        ->and($sentence)->toContain('Lina Haddad');

    app()->setLocale('ar');

    expect(__(RESPONSIBLE_INACTIVE_KEY, ['subject' => 'س', 'person' => 'ص']))->not->toStartWith('notifications.');
});

test('HR is read once however many centers match', function () {
    foreach (range(1, 5) as $index) {
        centerOwnedBy(insertHrEmployee(isActive: false));
    }

    DB::connection('hr')->flushQueryLog();
    DB::connection('hr')->enableQueryLog();
    scanResponsible();
    $employeeReads = collect(DB::connection('hr')->getQueryLog())
        ->filter(fn (array $q): bool => str_contains($q['query'], 'employees'))
        ->count();
    DB::connection('hr')->disableQueryLog();

    expect($employeeReads)->toBeLessThanOrEqual(2);
});

test('the reassign action is offered to someone who may change the center', function () {
    $center = centerOwnedBy(insertHrEmployee(isActive: false));

    $offered = fn (User $user): array => array_column(app(QuickActions::class)->forSubject('proposal_location', $center->id, $user), 'type');

    expect($offered($this->prManager))->toContain('location.reassign')
        ->and($offered($this->teamMember))->not->toContain('location.reassign');
});

test('the reassign action is not offered when the responsible is still here', function () {
    $center = centerOwnedBy(insertHrEmployee());

    $offered = array_column(app(QuickActions::class)->forSubject('proposal_location', $center->id, $this->prManager), 'type');

    expect($offered)->not->toContain('location.reassign');
});
