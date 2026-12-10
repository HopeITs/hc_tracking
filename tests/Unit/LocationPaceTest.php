<?php

use App\Enums\LocationState;
use App\Support\LocationPace;
use Carbon\CarbonImmutable;

test('a center is rated by its progress against the share of its period elapsed', function (LocationState $state, string $start, string $end, ?int $progress, string $expected) {
    $today = CarbonImmutable::parse('2026-07-01');

    expect(LocationPace::rate($state, CarbonImmutable::parse($start), CarbonImmutable::parse($end), $progress, $today))->toBe($expected);
})->with([
    'on pace' => [LocationState::Running, '2026-01-01', '2026-12-31', 50, 'on_track'],
    'a little behind' => [LocationState::Running, '2026-01-01', '2026-12-31', 40, 'slipping'],
    'far behind' => [LocationState::Running, '2026-01-01', '2026-12-31', 20, 'behind'],
    'past its end unfinished' => [LocationState::Running, '2025-01-01', '2026-03-31', 60, 'past_end'],
    'finished period without milestones' => [LocationState::Running, '2025-01-01', '2026-03-31', null, 'past_end'],
    'waiting for its template' => [LocationState::WaitingForTemplate, '2026-01-01', '2026-12-31', 10, 'not_started'],
    'not funded' => [LocationState::NotFunded, '2026-01-01', '2026-12-31', null, 'not_started'],
    'before its period starts' => [LocationState::NotStarted, '2026-09-01', '2027-08-31', 0, 'not_started'],
    'no weighted milestones' => [LocationState::Running, '2026-01-01', '2026-12-31', null, 'unmeasured'],
    'complete' => [LocationState::Running, '2026-01-01', '2026-12-31', 100, 'complete'],
    'stopped' => [LocationState::Stopped, '2025-01-01', '2025-12-31', 30, 'closed'],
    'ended with its proposal' => [LocationState::Ended, '2025-01-01', '2025-12-31', 30, 'closed'],
]);

test('weighted progress is a whole capped percentage, or null without weights', function () {
    expect(LocationPace::progress(25, 100))->toBe(25)
        ->and(LocationPace::progress(150, 100))->toBe(100)
        ->and(LocationPace::progress(0, 0))->toBeNull();
});

test('a center the donor never funded is not started, even when its planned end has passed', function () {
    expect(LocationPace::rate(
        LocationState::NotFunded,
        CarbonImmutable::parse('2025-01-01'),
        CarbonImmutable::parse('2025-12-31'),
        null,
        CarbonImmutable::parse('2026-06-01'),
    ))->toBe('not_started');
});
