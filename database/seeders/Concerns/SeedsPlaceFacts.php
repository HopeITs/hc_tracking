<?php

declare(strict_types=1);

namespace Database\Seeders\Concerns;

use App\Enums\AssignmentStatus;
use App\Models\ProposalLocation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Writes the facts a center's state is read from (spec 2026-12-09 §6.2): its
 * responsible's acceptance, MEAL's template confirmation, the day it joined
 * its proposal and the day it stopped. A center has no status or dates of its
 * own any more, so a seeder that wants a running or a stopped center writes
 * these instead.
 *
 * Seeders run with activity recording off, and HasAssignments then raises no
 * assignment when a row gets its responsible, so the acceptance is written
 * here directly. Dates of a row with HR centers go on its centers, as the
 * period rule reads them there.
 */
trait SeedsPlaceFacts
{
    /**
     * The center is delivering: its responsible accepted it and MEAL
     * confirmed its report template.
     */
    protected function markPlaceRunning(ProposalLocation $row, ?CarbonInterface $acceptedAt = null): void
    {
        $this->acknowledgeResponsible($row, $acceptedAt);
        $row->markTemplateConfirmed();
    }

    /**
     * The responsible accepted the center: the standing assignment of the
     * row's responsible is acknowledged, raised first when there is none or
     * when it names someone else. A row with no responsible, or whose
     * responsible declined it, is left as it is.
     */
    protected function acknowledgeResponsible(ProposalLocation $row, ?CarbonInterface $acceptedAt = null): void
    {
        $employeeId = $row->responsible_employee_id;

        if ($employeeId === null) {
            return;
        }

        $current = $row->currentAssignment('responsible_employee_id');

        if ($current !== null && (int) $current->employee_id !== (int) $employeeId) {
            $current->supersede();
            $current = null;
        }

        $answer = ['status' => AssignmentStatus::Acknowledged, 'responded_at' => $acceptedAt ?? now()];

        if ($current === null) {
            $row->assignments()->create(['field' => 'responsible_employee_id', 'employee_id' => (int) $employeeId, ...$answer]);
        } elseif ($current->status === AssignmentStatus::Pending) {
            $current->forceFill($answer)->save();
        }

        $row->unsetRelation('ownerAssignment');
    }

    /**
     * The center joined its proposal after the proposal started.
     */
    protected function joinPlace(ProposalLocation $row, CarbonInterface|string $joinedOn): void
    {
        $this->writePlaceDates($row, ['joined_on' => CarbonImmutable::parse($joinedOn)->toDateString()]);
    }

    /**
     * The center stopped on a day, for a reason.
     */
    protected function stopPlace(ProposalLocation $row, CarbonInterface|string $stoppedOn, string $reason): void
    {
        $this->writePlaceDates($row, ['stopped_on' => CarbonImmutable::parse($stoppedOn)->toDateString(), 'stopped_reason' => $reason]);
    }

    /**
     * Dates on the row's HR centers when it has some, else on the row.
     *
     * @param  array<string, string>  $values
     */
    private function writePlaceDates(ProposalLocation $row, array $values): void
    {
        if ($row->centers()->exists()) {
            $row->centers()->update($values);
            $row->unsetRelation('centers');

            return;
        }

        $row->forceFill($values)->saveQuietly();
    }
}
