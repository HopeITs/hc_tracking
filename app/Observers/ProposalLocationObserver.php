<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Activity;
use App\Models\Assignment;
use App\Models\ProposalLocation;

/**
 * Removes a deleted location row's mirrored owner assignments.
 *
 * `assignments.assignable_id` carries no foreign key — a polymorphic column
 * cannot — so nothing at the database level removes these rows, exactly as
 * with `media` (see MediaOwnerObserver). It did not matter while only
 * projects held assignments, because a project is archived and never deleted;
 * a location row **is** deleted (ProposalLocationRows::replace and
 * detachProject), so from Y-11 this observer is what keeps them from
 * outliving their row.
 *
 * It also tells a center's responsible they were put in charge, as
 * `location.owner_changed` with the row as subject: when the row is born
 * with a responsible, and whenever its responsible changes. That is the
 * notification its responsible answers with acknowledge or reject
 * (`QuickActions`). A center's birth is no event of its own any more
 * (spec 2026-12-09). A deleted row is still history: nothing is recorded
 * for it.
 */
class ProposalLocationObserver
{
    /**
     * A row born with a responsible appoints them: the same
     * `location.owner_changed` a later change records, from nobody.
     */
    public function created(ProposalLocation $row): void
    {
        if (! Activity::isRecording() || $row->responsible_employee_id === null) {
            return;
        }

        $row->recordActivity('location.owner_changed', changes: [
            'responsible_employee_id' => [null, $row->responsible_employee_id],
        ]);
    }

    /**
     * Putting someone new in charge of a place is `location.owner_changed`
     * with the row as subject (Y-17). `HasAssignments` has already raised
     * the appointment by now; this is the activity whose fan-out carries it
     * to them, with the acknowledge and reject actions attached
     * (`QuickActions`). The location recipients read
     * `responsible_employee_id` from the change for exactly this event.
     *
     * Nothing else a row's save touches is recorded: `SaveProposal` records
     * the set's change once, with counts.
     */
    public function updated(ProposalLocation $row): void
    {
        if (! Activity::isRecording() || ! $row->wasChanged('responsible_employee_id')) {
            return;
        }

        $row->recordActivity('location.owner_changed', changes: [
            'responsible_employee_id' => [
                $row->getOriginal('responsible_employee_id'),
                $row->responsible_employee_id,
            ],
        ]);
    }

    public function deleting(ProposalLocation $row): void
    {
        Assignment::query()
            ->where('assignable_type', $row->getMorphClass())
            ->where('assignable_id', $row->getKey())
            ->delete();
    }
}
