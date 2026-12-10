<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\ProposalLocation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A running center's period grew (contracts.md §5, Y-17). A center follows
 * its proposal (spec 2026-12-09), so ExtendProposal raises it for every
 * center whose template is confirmed and that is not stopped; the listener
 * generates the new months of its monthly reports.
 */
final class LocationPeriodChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly ProposalLocation $row,
        public readonly CarbonImmutable $oldStart,
        public readonly CarbonImmutable $oldEnd,
        public readonly CarbonImmutable $newStart,
        public readonly CarbonImmutable $newEnd,
    ) {}
}
