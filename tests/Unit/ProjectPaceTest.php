<?php

use App\Support\ProjectPace;
use Carbon\CarbonImmutable;

test('a project is rated by its progress against the share of its window elapsed', function (string $status, string $start, string $end, ?int $progress, string $expected) {
    $today = CarbonImmutable::parse('2026-07-01');

    expect(ProjectPace::rate($status, CarbonImmutable::parse($start), CarbonImmutable::parse($end), $progress, $today))->toBe($expected);
})->with([
    'on pace' => ['active', '2026-01-01', '2026-12-31', 50, 'on_track'],
    'a little behind' => ['active', '2026-01-01', '2026-12-31', 40, 'slipping'],
    'far behind' => ['active', '2026-01-01', '2026-12-31', 20, 'behind'],
    'past its end unfinished' => ['active', '2025-01-01', '2026-03-31', 60, 'past_end'],
    'finished window without milestones' => ['active', '2025-01-01', '2026-03-31', null, 'past_end'],
    'not yet active' => ['approved', '2026-01-01', '2026-12-31', 10, 'not_started'],
    'starts in the future' => ['active', '2026-09-01', '2027-08-31', 0, 'not_started'],
    'no weighted milestones' => ['active', '2026-01-01', '2026-12-31', null, 'unmeasured'],
    'complete' => ['active', '2026-01-01', '2026-12-31', 100, 'complete'],
    'closed' => ['closed', '2025-01-01', '2025-12-31', 30, 'closed'],
])->skip('Removed with the project page (spec 2026-12-09): ProjectPace is deleted with the Projects directory and desk cards that rated a project; LocationPaceTest covers its replacement');

test('weighted progress is a whole capped percentage, or null without weights', function () {
    expect(ProjectPace::progress(25, 100))->toBe(25)
        ->and(ProjectPace::progress(150, 100))->toBe(100)
        ->and(ProjectPace::progress(0, 0))->toBeNull();
})->skip('Removed with the project page (spec 2026-12-09): ProjectPace is deleted with the Projects directory and desk cards that rated a project; LocationPaceTest covers its replacement');
