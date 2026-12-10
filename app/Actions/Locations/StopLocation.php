<?php

declare(strict_types=1);

namespace App\Actions\Locations;

use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Support\Locations\LocationPeriodGrowth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Stop a center of a proposal from a date, or run it again (spec 2026-12-09
 * §6.2). A center has no lifecycle of its own any more: stopping it only
 * writes its stop date and the reason.
 *
 * - A row with HR centers stops **one HR center at a time** (`$centerId`);
 *   the row keeps running while any of its centers runs. A row-level stop is
 *   refused for such a row.
 * - A row with no HR center (field work, or centre not set) carries the
 *   dates on the row itself (`$centerId` null).
 * - A null `$on` clears the stop date and its reason: the center runs again.
 * - Only a center of a proposal the donor approved can stop or run again:
 *   before that the center has not started, so there is nothing to stop.
 * - Stopping needs a reason, and the stop date may not fall before the day
 *   the center started (`ProposalLocation::periodForCenter()`).
 *
 * Authorized through `ProposalLocationPolicy::stop`, and again under the
 * row's lock. Records `location.stopped` or `location.restarted` on the row,
 * with ids only: the reason is free text and stays on the center. A period
 * that grew (a stop cleared or moved later) raises `LocationPeriodChanged`,
 * so the missing monthly reports are generated (LocationPeriodGrowth).
 */
final class StopLocation
{
    /**
     * @throws ValidationException
     */
    public function handle(ProposalLocation $row, ?int $centerId, ?CarbonImmutable $on, ?string $reason): void
    {
        Gate::authorize('stop', $row);

        DB::transaction(function () use ($row, $centerId, $on, $reason): void {
            $locked = ProposalLocation::query()
                ->with(['proposal', 'centers', 'ownerAssignment'])
                ->whereKey($row->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            Gate::authorize('stop', $locked);

            if ($locked->proposal?->status->isApprovedByDonor() !== true) {
                throw ValidationException::withMessages(['stopOn' => __('centers.stop.not_funded')]);
            }

            $center = $this->centerOf($locked, $centerId);
            $was = $center === null ? $locked->stopped_on : $center->stopped_on;

            if ($on === null) {
                if ($was === null) {
                    return;
                }

                $this->write($locked, $center, null, null);
                $locked->recordActivity('location.restarted', properties: ['center_id' => $centerId]);

                return;
            }

            $reason = trim((string) $reason);

            if ($reason === '') {
                throw ValidationException::withMessages(['stopReason' => __('centers.stop.reason_required')]);
            }

            if (mb_strlen($reason) > 500) {
                throw ValidationException::withMessages(['stopReason' => __('validation.max.string', ['attribute' => __('centers.stop.reason'), 'max' => 500])]);
            }

            $start = $locked->periodForCenter($centerId)[0];

            if ($start !== null && $on->startOfDay()->lt($start->startOfDay())) {
                throw ValidationException::withMessages(['stopOn' => __('centers.stop.before_start', ['date' => $start->translatedFormat(__('formats.date'))])]);
            }

            $this->write($locked, $center, $on, $reason);
            $locked->recordActivity('location.stopped', changes: [
                'stopped_on' => [$was?->toDateString(), $on->toDateString()],
            ], properties: ['center_id' => $centerId]);
        });

        $row->unsetRelation('centers');
        $row->refresh();
    }

    /**
     * The HR center being stopped, or null for the row itself. A center that
     * is not on the row is refused, and so is a row-level stop of a row that
     * runs from HR centers.
     *
     * @throws ValidationException
     */
    private function centerOf(ProposalLocation $row, ?int $centerId): ?ProposalLocationCenter
    {
        if ($centerId === null) {
            if ($row->centers->isNotEmpty()) {
                throw ValidationException::withMessages(['stopCenterId' => __('centers.stop.through_centers')]);
            }

            return null;
        }

        $center = $row->centers->first(fn (ProposalLocationCenter $one): bool => $one->center_id === $centerId);

        if ($center === null) {
            throw ValidationException::withMessages(['stopCenterId' => __('centers.stop.unknown_center')]);
        }

        return $center;
    }

    /**
     * Write the stop date and the reason on the HR center (by query: its key
     * is composite) or on the row.
     */
    private function write(ProposalLocation $row, ?ProposalLocationCenter $center, ?CarbonImmutable $on, ?string $reason): void
    {
        $values = ['stopped_on' => $on?->toDateString(), 'stopped_reason' => $reason];
        $before = LocationPeriodGrowth::of($row);

        if ($center !== null) {
            $row->centers()->where('center_id', $center->center_id)->update($values);
        } else {
            ProposalLocation::query()->whereKey($row->getKey())->update($values);
        }

        LocationPeriodGrowth::announce($row, $before);
    }
}
