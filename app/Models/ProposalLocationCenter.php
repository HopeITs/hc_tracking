<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One HR center of a proposal location row (contracts.md §7, W-34a). The
 * table has a composite primary key and no timestamps; rows are inserted
 * and deleted through the row's `centers()` relation.
 *
 * Each physical center keeps its own optional dates (spec 2026-12-09 §6.1):
 * joined on (empty = the proposal's start) and stopped on with a reason
 * (empty = runs to the proposal's end). They are written by query, keyed on
 * the composite key, since Eloquent cannot save a composite-key model.
 *
 * @property int $proposal_location_id
 * @property int $center_id
 * @property CarbonImmutable|null $joined_on
 * @property CarbonImmutable|null $stopped_on
 * @property string|null $stopped_reason
 */
#[Fillable(['proposal_location_id', 'center_id', 'joined_on', 'stopped_on', 'stopped_reason'])]
class ProposalLocationCenter extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proposal_location_id' => 'integer',
            'center_id' => 'integer',
            'joined_on' => 'date',
            'stopped_on' => 'date',
        ];
    }

    /**
     * Whether this center was stopped before a day (today by default):
     * running through its stop date, stopped from the day after.
     */
    public function hasStopped(?CarbonImmutable $on = null): bool
    {
        return $this->stopped_on !== null && $this->stopped_on->lt(($on ?? CarbonImmutable::today())->startOfDay());
    }

    /**
     * @return BelongsTo<ProposalLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(ProposalLocation::class, 'proposal_location_id');
    }

    /**
     * The center itself, from the in-memory HR lookup (active or not).
     */
    public function center(): ?HrCenter
    {
        return HrCenter::remembered($this->center_id);
    }
}
