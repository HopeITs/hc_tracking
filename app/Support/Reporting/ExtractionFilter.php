<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use Carbon\CarbonImmutable;

/**
 * The combined filter of the report extraction (Y-05, D-79, contracts §14.1):
 * proposal · city · program · center · from / to, plus donor, library
 * indicator, pillar and "my places". `from` and `to` are months (inclusive),
 * kept as their first day; an open end means "from the first month" / "to
 * this month". The Field work (`cityWide`, D-88) and Center not set
 * (`centerUnset`, D-82) places each exclude `centerId`.
 */
final readonly class ExtractionFilter
{
    public ?int $centerId;

    public ?CarbonImmutable $from;

    public ?CarbonImmutable $to;

    /**
     * @param  list<int>|null  $programIds  limits every read to these programs (a program manager's own, Task 3.1); null is no limit, an empty list selects nothing
     * @param  bool  $coveredOnly  limits every read to the places the signed-in MEAL officer covers (CombinedReportsScope::coveredPlacesOnly), like "my places" but not a choice
     */
    public function __construct(
        public ?int $proposalId = null,
        public ?int $cityId = null,
        public ?int $programId = null,
        ?int $centerId = null,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $to = null,
        public ?int $donorId = null,
        public ?int $indicatorId = null,
        public ?int $pillarId = null,
        public bool $mine = false,
        public bool $cityWide = false,
        public bool $centerUnset = false,
        public ?array $programIds = null,
        public bool $coveredOnly = false,
    ) {
        $this->centerId = $cityWide || $centerUnset ? null : $centerId;
        $this->from = $from?->startOfMonth()->startOfDay();
        $this->to = $to?->startOfMonth()->startOfDay();
    }

    /**
     * Whether a city, program, center, Field work or Center not set filter is
     * on (the place filters read the report template).
     */
    public function hasPlaceFilter(): bool
    {
        return $this->cityId !== null || $this->programId !== null || $this->centerId !== null || $this->cityWide || $this->centerUnset;
    }

    /**
     * A donor or proposal filter selects the donor view; otherwise the
     * center view (contracts §14.1).
     */
    public function isDonorView(): bool
    {
        return $this->donorId !== null || $this->proposalId !== null;
    }
}
