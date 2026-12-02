<?php

declare(strict_types=1);

use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Support\Reporting\QuarterEnds;
use Carbon\CarbonImmutable;

/*
| One template shared by proposals that start in different months: each
| month only the proposals whose own quarter ends there are asked (Q14).
*/

it('lists only the proposals whose quarter ends in the month', function (): void {
    $january = Proposal::factory()->create(['planned_date_begin' => '2026-01-10']);
    $november = Proposal::factory()->create(['planned_date_begin' => '2026-11-03']);
    $template = ReportTemplate::factory()->create();
    $template->proposals()->detach();
    $template->proposals()->attach([$november->id => ['joined_at' => now()], $january->id => ['joined_at' => now()]]);

    $december = QuarterEnds::proposalsEndingIn($template, CarbonImmutable::parse('2026-12-15'));
    $next = QuarterEnds::proposalsEndingIn($template, CarbonImmutable::parse('2027-01-01'));
    $none = QuarterEnds::proposalsEndingIn($template, CarbonImmutable::parse('2026-11-01'));

    expect($december->pluck('id')->all())->toBe([$january->id])
        ->and($next->pluck('id')->all())->toBe([$november->id])
        ->and($none)->toBeEmpty();
});

it('orders the proposals by id', function (): void {
    $first = Proposal::factory()->create(['planned_date_begin' => '2026-01-05']);
    $second = Proposal::factory()->create(['planned_date_begin' => '2025-10-20']);
    $template = ReportTemplate::factory()->create();
    $template->proposals()->detach();
    $template->proposals()->attach([$second->id => ['joined_at' => now()], $first->id => ['joined_at' => now()]]);

    $ending = QuarterEnds::proposalsEndingIn($template, CarbonImmutable::parse('2026-03-01'));

    expect($ending->pluck('id')->all())->toBe([$first->id, $second->id]);
});
