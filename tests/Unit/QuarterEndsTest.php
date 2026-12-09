<?php

declare(strict_types=1);

use App\Models\Proposal;
use App\Support\Reporting\QuarterEnds;
use Carbon\CarbonImmutable;
use Tests\TestCase;

uses(TestCase::class);

/*
| Quarter-end questions are asked per proposal, every 3 months from the
| proposal's own start month (Q14, Q22).
*/

function quarterProposal(string $planned, ?string $actual = null): Proposal
{
    return new Proposal(['planned_date_begin' => $planned, 'actual_date_begin' => $actual]);
}

it('starts at the first day of the planned begin month', function (): void {
    expect(QuarterEnds::startOf(quarterProposal('2026-03-15'))->toDateString())->toBe('2026-03-01');
});

it('prefers the actual begin over the planned one', function (): void {
    expect(QuarterEnds::startOf(quarterProposal('2026-03-15', '2026-05-20'))->toDateString())->toBe('2026-05-01');
});

it('ends a quarter every third month from the start month', function (string $start, array $yes, array $no): void {
    $proposal = quarterProposal($start);

    foreach ($yes as $month) {
        expect(QuarterEnds::endsIn($proposal, CarbonImmutable::parse($month)))->toBeTrue($month);
    }
    foreach ($no as $month) {
        expect(QuarterEnds::endsIn($proposal, CarbonImmutable::parse($month)))->toBeFalse($month);
    }
})->with([
    'january start' => ['2026-01-01', ['2026-03-10', '2026-06-30', '2026-09-01', '2026-12-31'], ['2026-01-01', '2026-02-01', '2026-04-15', '2026-05-01']],
    'november start' => ['2026-11-01', ['2027-01-20', '2027-04-01', '2027-07-31', '2027-10-01'], ['2026-12-01', '2027-02-01', '2027-03-01']],
    'mid-month begin' => ['2026-03-15', ['2026-05-01', '2026-08-01'], ['2026-06-01', '2026-03-31']],
    'december start rolls the year' => ['2026-12-05', ['2027-02-01', '2027-05-01'], ['2027-01-01', '2027-03-01']],
]);

it('never ends a quarter before the start month', function (): void {
    $proposal = quarterProposal('2026-06-10');

    expect(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2026-03-01')))->toBeFalse()
        ->and(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2025-12-01')))->toBeFalse();
});

it('counts from the actual begin when it differs from the planned one', function (): void {
    $proposal = quarterProposal('2026-01-01', '2026-02-10');

    expect(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2026-03-01')))->toBeFalse()
        ->and(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2026-04-01')))->toBeTrue();
});

it('never ends a quarter after the proposal\'s last month, an extension counting', function (): void {
    $proposal = new Proposal(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-11-30']);

    expect(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2026-09-01')))->toBeTrue()
        ->and(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2026-12-01')))->toBeFalse();

    $proposal->extended_date_end = CarbonImmutable::parse('2027-03-31');

    expect(QuarterEnds::endsIn($proposal, CarbonImmutable::parse('2026-12-01')))->toBeTrue();
});
