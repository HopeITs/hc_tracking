<?php

use App\Models\Activity;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\Alerts\DeadlineCatalog;
use App\Notifications\Alerts\DeadlineItem;
use App\Notifications\Alerts\DueSoonScanner;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\OverdueScanner;
use App\Notifications\SubjectLinks;
use App\Support\Desk\NavDeadlines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| A running center's end is a deadline for its responsible (restored on the
| center model after the project removal of 2026-12-09). Counted on a
| Monday-to-Friday week; 2026-09-21 is a Monday.
*/
beforeEach(function () {
    app(NotificationSettings::class)->save(['working_days' => [1, 2, 3, 4, 5]]);
    $this->employee = insertHrEmployee();
    $this->responsible = Activity::withoutRecording(fn (): User => userWithRole('Team Member', $this->employee));
});

/**
 * A running center of a proposal that ends on the given day.
 *
 * @param  array<string, mixed>  $attributes
 */
function endingCenter(string $end, array $attributes = []): ProposalLocation
{
    return placeRowFrom(['user_id' => test()->employee, 'name' => 'Water Network', 'start_date' => '2026-01-01', 'end_date' => $end, ...$attributes], 'active');
}

/**
 * @return list<DeadlineItem>
 */
function centerItems(ProposalLocation $row, string $limit = '2026-12-31'): array
{
    return array_values(app(DeadlineCatalog::class)->items(CarbonImmutable::parse($limit))
        ->filter(fn (DeadlineItem $item): bool => $item->subjectType === 'proposal_location' && $item->subjectId === $row->id)
        ->all());
}

test('a running center ending in seven working days tells its responsible, and the alert opens its card', function () {
    $row = endingCenter('2026-09-30');
    $this->travelTo(CarbonImmutable::parse('2026-09-21 09:00'));

    expect(app(DueSoonScanner::class)->scan(CarbonImmutable::now()))->toBeGreaterThanOrEqual(1);

    $notification = UserNotification::query()->forUser($this->responsible)->sole();

    expect($notification->subject_type)->toBe('proposal_location')
        ->and($notification->subject_id)->toBe($row->id)
        ->and($notification->module)->toBe('locations')
        ->and(sentencesFor($this->responsible)[0])->toContain('Water Network')
        ->and(app(SubjectLinks::class)->urlFor($notification))->toBe($row->url())
        ->and($row->url())->toEndWith('#center-'.$row->id);

    // The same stage is not sent twice.
    app(DueSoonScanner::class)->scan(CarbonImmutable::now());

    expect(UserNotification::query()->forUser($this->responsible)->count())->toBe(1);
});

test('a stopped center raises nothing', function () {
    $row = endingCenter('2026-09-30', ['stopped_on' => '2026-09-15']);
    $this->travelTo(CarbonImmutable::parse('2026-09-21 09:00'));

    app(DueSoonScanner::class)->scan(CarbonImmutable::now());

    expect(centerItems($row))->toBe([])
        ->and(UserNotification::query()->forUser($this->responsible)->count())->toBe(0);
});

test('a center past its end has ended and is never overdue', function () {
    $row = endingCenter('2026-09-18');
    $this->travelTo(CarbonImmutable::parse('2026-09-23 09:00'));

    app(OverdueScanner::class)->scan(CarbonImmutable::now());

    expect(centerItems($row))->toBe([])
        ->and(UserNotification::query()->forUser($this->responsible)->count())->toBe(0);
});

test('a row with two HR centers, one stopped already, is due on the running one\'s window end', function () {
    $row = endingCenter('2026-12-31');
    $second = insertHrCenter((int) $row->city_id, 'Second Center');
    $first = $row->centers()->value('center_id');
    $row->centers()->create(['center_id' => $second]);
    $stop = fn (int $centerId, string $on) => DB::table('proposal_location_centers')
        ->where('proposal_location_id', $row->id)->where('center_id', $centerId)->update(['stopped_on' => $on]);
    $stop($first, '2026-09-10');
    $stop($second, '2026-09-30');
    $this->travelTo(CarbonImmutable::parse('2026-09-21 09:00'));

    $items = centerItems($row);

    expect($items)->toHaveCount(1)
        ->and($items[0]->dueDate->toDateString())->toBe('2026-09-30')
        ->and($items[0]->module)->toBe('locations')
        ->and($items[0]->directUserIds)->toBe([$this->responsible->id]);
});

test('the catalog reads many centers in a fixed number of queries', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-21 09:00'));
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $count = function () use (&$queries): int {
        $queries = 0;
        app(DeadlineCatalog::class)->items(CarbonImmutable::parse('2026-12-31'));

        return $queries;
    };

    endingCenter('2026-09-30');
    // Counted warm: a new center refreshes the remembered program and HR
    // center lists once, whatever the number of rows.
    $count();
    $one = $count();

    foreach (range(1, 4) as $more) {
        endingCenter('2026-09-30');
    }

    $count();

    expect($count())->toBe($one);
});

test('a center ending within days makes the Centers link\'s group glow for its responsible', function () {
    endingCenter('2026-09-24');
    $this->travelTo(CarbonImmutable::parse('2026-09-21 09:00'));

    expect(app(NavDeadlines::class)->modulesFor($this->responsible))->toContain('locations');

    $html = $this->actingAs($this->responsible)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toMatch('/data-side-group-toggle="funding_finance"\s+data-side-group-modules="[^"]*\blocations\b[^"]*"\s+title="[^"]*"\s+data-side-due/');
});
