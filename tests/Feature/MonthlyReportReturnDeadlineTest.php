<?php

use App\Actions\MonthlyReports\DecideMonthlyReportReopen;
use App\Actions\MonthlyReports\ReturnMonthlyReport;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportReopenRequest;
use App\Notifications\Alerts\DeadlineCatalog;
use App\Support\MonthlyReportPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| A report sent back after its own deadline (returned by its validator, or
| reopened by a granted request) gets a new one: the next working day,
| skipping the project's weekend and HR holidays (Managers UAT, 2026-11-10).
| It is late only once that day has ended. The month's own deadline skips
| HR holidays too.
|
| The October 2026 report of a Monday-to-Friday project is due on Wednesday
| 4 November (three working days after 31 October).
*/

beforeEach(function () {
    $this->city = insertHrCity('Aleppo');
    $this->center = insertHrCenter($this->city);
    $this->ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Managers', $this->ownerEmployee);
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
    $this->officer = userWithRole('MEAL', $this->officerEmployee);

    $this->row = placeRowFrom([
        'city_id' => $this->city,
        'center_id' => $this->center,
        'user_id' => $this->ownerEmployee,
        'start_date' => '2026-10-01',
        'end_date' => '2026-12-31',
        'working_days' => [1, 2, 3, 4, 5],
    ], 'active');
    $this->report = Activity::withoutRecording(function (): MonthlyReport {
        $report = MonthlyReport::factory()->submitted()->create([
            'report_template_id' => templateAtRow($this->row)->id, 'period' => '2026-10-01', 'submitted_by' => $this->owner->id, 'prepared_by' => $this->owner->id,
        ]);
        MonthlyReportLine::factory()->create(['monthly_report_id' => $report->id]);

        return $report;
    });
});

/**
 * The officer returns the October report at the given moment.
 */
function returnOctoberReport(string $at): MonthlyReport
{
    test()->travelTo($at);
    test()->actingAs(test()->officer);

    return app(ReturnMonthlyReport::class)->handle(test()->report->fresh(), MonthlyReportStatus::Submitted, 'Please recheck the totals.');
}

test('a report returned on or before its own deadline keeps that deadline', function () {
    expect(returnOctoberReport('2026-11-04 15:00:00')->revised_due_on)->toBeNull();
});

test('a report returned after its deadline is due the next working day', function (string $returnedAt, string $dueOn) {
    expect(returnOctoberReport($returnedAt)->revised_due_on?->toDateString())->toBe($dueOn);
})->with([
    'returned on a Thursday, due Friday' => ['2026-11-12 10:00:00', '2026-11-13'],
    'returned on a Friday, the weekend is skipped' => ['2026-11-13 16:30:00', '2026-11-16'],
    'returned on a Saturday, due Monday' => ['2026-11-14 09:00:00', '2026-11-16'],
]);

test('an HR holiday of the project\'s center, city or program is skipped like a weekend', function (string $type, string $owner) {
    $ids = ['center' => $this->center, 'city' => $this->city, 'program' => $this->row->program_id];
    insertHrHoliday($type, $ids[$owner], '2026-11-16', '2026-11-17');

    expect(returnOctoberReport('2026-11-13 16:30:00')->revised_due_on?->toDateString())->toBe('2026-11-18');
})->with([
    'a center holiday' => ['App\Models\Center', 'center'],
    'a city holiday' => ['App\Models\City', 'city'],
    'a program holiday' => ['App\Models\Program', 'program'],
]);

test('a recurring holiday counts every year, and a holiday of another center does not count', function () {
    insertHrHoliday('App\Models\Center', $this->center, '2020-11-16', isRecurring: true);
    insertHrHoliday('App\Models\Center', insertHrCenter($this->city, 'Other center'), '2026-11-17');

    expect(returnOctoberReport('2026-11-13 16:30:00')->revised_due_on?->toDateString())->toBe('2026-11-17');
});

test('the returned report is not overdue on its new deadline and is overdue the day after', function () {
    returnOctoberReport('2026-11-12 10:00:00');
    $state = fn (): string => Livewire::actingAs($this->owner)->test('desk.panels.matrix', ['size' => 'XL'])->instance()->stateOf($this->report->fresh());

    $this->travelTo('2026-11-13 16:59:00');
    expect($state())->toBe('returned');

    $this->travelTo('2026-11-14 08:00:00');
    expect($state())->toBe('late');
});

test('alerts and the desk matrix follow the new deadline', function () {
    returnOctoberReport('2026-11-12 10:00:00');

    $this->travelTo('2026-11-13 10:00:00');
    $item = app(DeadlineCatalog::class)->items(CarbonImmutable::parse('2026-11-30'))->first(fn ($item): bool => $item->subjectType === 'monthly_report' && $item->subjectId === $this->report->id);
    $matrix = Livewire::actingAs($this->owner)->test('desk.panels.matrix', ['size' => 'XL']);

    expect($item?->dueDate->toDateString())->toBe('2026-11-13')
        ->and($matrix->instance()->stateOf($this->report->fresh()))->toBe('returned');

    $this->travelTo('2026-11-14 10:00:00');

    expect($matrix->instance()->stateOf($this->report->fresh()))->toBe('late');
});

/**
 * The October report validated, with a pending reopen request of its owner;
 * the MEAL Manager slot holder grants or denies it at the given moment.
 */
function decideOctoberReopen(string $at, bool $grant): MonthlyReport
{
    Activity::withoutRecording(function (): void {
        test()->report->forceFill(['status' => MonthlyReportStatus::Validated, 'validated_at' => '2026-11-07 10:00:00'])->save();
        MonthlyReportReopenRequest::factory()->create(['monthly_report_id' => test()->report->id, 'requested_by' => test()->owner->id]);
    });
    $decider = mealManager();
    test()->travelTo($at);
    test()->actingAs($decider);

    app(DecideMonthlyReportReopen::class)->handle(
        test()->report->fresh(),
        MonthlyReportReopenRequest::query()->sole()->id,
        MonthlyReportStatus::Validated,
        $grant,
        $grant ? null : 'The totals match the attendance sheets.',
    );

    return test()->report->fresh();
}

test('a reopen granted after the deadline is due the next working day, and a denial changes no deadline', function () {
    expect(decideOctoberReopen('2026-11-13 16:30:00', grant: true))
        ->status->toBe(MonthlyReportStatus::Draft)
        ->revised_due_on?->toDateString()->toBe('2026-11-16');
});

test('a denied reopen keeps the report validated with no new deadline', function () {
    expect(decideOctoberReopen('2026-11-13 16:30:00', grant: false))
        ->status->toBe(MonthlyReportStatus::Validated)
        ->revised_due_on->toBeNull();
});

test('a reopened report is a draft on the desk matrix until its new deadline ends, then late', function () {
    decideOctoberReopen('2026-11-13 16:30:00', grant: true);
    $matrix = Livewire::actingAs($this->owner)->test('desk.panels.matrix', ['size' => 'XL']);

    $this->travelTo('2026-11-16 12:00:00');
    expect($matrix->instance()->stateOf($this->report->fresh()))->toBe('draft');

    $this->travelTo('2026-11-17 08:00:00');
    expect($matrix->instance()->stateOf($this->report->fresh()))->toBe('late');
});

test('the month\'s own deadline skips HR holidays', function () {
    insertHrHoliday('App\Models\Center', $this->center, '2026-11-03');

    // Three working days after 31 October without Tuesday 3 November: Mon 2, Wed 4, Thu 5 November.
    expect(MonthlyReportPeriods::for(templatesOfRow($this->row)->orderBy('id')->firstOrFail())->dueDate(CarbonImmutable::parse('2026-10-01'))->toDateString())->toBe('2026-11-05');
});

test('a holiday on the month\'s last day moves its last working day, so the report may be submitted the day before', function (bool $holiday) {
    if ($holiday) {
        insertHrHoliday('App\Models\Center', $this->center, '2026-11-30');
    }
    $november = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => templateAtRow($this->row)->id, 'period' => '2026-11-01']));
    $this->travelTo('2026-11-27 10:00:00');

    // Friday 27 November; Monday 30 November is the month's last day.
    expect(MonthlyReportPeriods::for(templatesOfRow($this->row)->orderBy('id')->firstOrFail())->canSubmit($november) === __('monthly_reports.submit_too_early'))->toBe(! $holiday);
})->with(['a working Monday 30th' => false, 'a holiday on Monday 30th' => true]);

test('a holiday longer than a week at the month end moves the last working day back across all of it', function () {
    // A center holiday from Monday 14 to Thursday 31 December 2026: the last working day is Friday 11 December.
    insertHrHoliday('App\Models\Center', $this->center, '2026-12-14', '2026-12-31');
    $december = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => templateAtRow($this->row)->id, 'period' => '2026-12-01']));
    $periods = fn (): MonthlyReportPeriods => MonthlyReportPeriods::for(templatesOfRow($this->row)->orderBy('id')->firstOrFail());

    $this->travelTo('2026-12-10 10:00:00');
    expect($periods()->canSubmit($december))->toBe(__('monthly_reports.submit_too_early'));

    $this->travelTo('2026-12-11 10:00:00');
    expect($periods()->canSubmit($december))->toBeNull();
});

test('submit opens on the last working day of the month at midnight, not a second before', function () {
    $december = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => templateAtRow($this->row)->id, 'period' => '2026-12-01']));
    $periods = fn (): MonthlyReportPeriods => MonthlyReportPeriods::for(templatesOfRow($this->row)->orderBy('id')->firstOrFail());

    // Thursday 31 December 2026 is the month's last day and a working day.
    $this->travelTo('2026-12-30 23:59:59');
    expect($periods()->canSubmit($december))->toBe(__('monthly_reports.submit_too_early'));

    $this->travelTo('2026-12-31 00:00:01');
    expect($periods()->canSubmit($december))->toBeNull();
});

/*
| Site default (Task 2.6): the working week is Sunday to Thursday and a
| monthly report is due 3 working days after its month ends.
*/
test('with the site defaults the December 2026 report is due on Tuesday 5 January 2027', function () {
    Activity::withoutRecording(fn () => $this->row->forceFill(['working_days' => null])->save());
    $template = templatesOfRow($this->row)->orderBy('id')->firstOrFail();

    // Fri 1 and Sat 2 January are the weekend; Sun 3, Mon 4, Tue 5 are the three working days.
    expect(MonthlyReportPeriods::for($template)->dueDate(CarbonImmutable::parse('2026-12-01'))->toDateString())->toBe('2027-01-05');
});

test('with the site defaults a month is due on its third working day, whatever weekday it ends on, across the year end', function (string $month, string $due) {
    Activity::withoutRecording(fn () => $this->row->forceFill(['working_days' => null])->save());

    expect(MonthlyReportPeriods::for(templatesOfRow($this->row)->orderBy('id')->firstOrFail())->dueDate(CarbonImmutable::parse($month))->toDateString())->toBe($due);
})->with([
    'July 2026 ends on a Friday' => ['2026-07-01', '2026-08-04'],
    'October 2026 ends on a Saturday' => ['2026-10-01', '2026-11-03'],
    'January 2027 ends on a Sunday' => ['2027-01-01', '2027-02-03'],
]);

test('the shipped defaults are a Sunday-to-Thursday week and a 3 working day deadline', function () {
    expect(config('notifications.defaults.working_days'))->toBe([7, 1, 2, 3, 4])
        ->and(config('notifications.defaults.monthly_report_due_working_days'))->toBe(3);
});

test('the migration moves old stored defaults to the new ones and leaves customised values alone', function (array $stored, array $expected) {
    foreach ($stored as $key => $value) {
        DB::table('notification_settings')->insert(['key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }

    (require base_path('database/migrations/2026_12_02_120000_update_default_working_week_and_report_due_days.php'))->up();

    expect(DB::table('notification_settings')->pluck('value', 'key')->map(fn (string $value): mixed => json_decode($value, true))->all())->toBe($expected);
})->with([
    'both still the old defaults' => [
        ['working_days' => [1, 2, 3, 4, 5], 'monthly_report_due_working_days' => 5],
        ['working_days' => [7, 1, 2, 3, 4], 'monthly_report_due_working_days' => 3],
    ],
    'both customised' => [
        ['working_days' => [2, 3, 4, 5, 6], 'monthly_report_due_working_days' => 7],
        ['working_days' => [2, 3, 4, 5, 6], 'monthly_report_due_working_days' => 7],
    ],
    'nothing stored' => [[], []],
]);
