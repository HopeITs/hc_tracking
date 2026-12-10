<?php

declare(strict_types=1);

namespace App\Notifications\Recipients;

use App\Enums\NotificationPriority;
use App\Models\Activity;
use App\Models\HrContract;
use App\Models\Program;
use App\Models\ProposalLocation;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Centers and the records hanging off them: the center's responsible
 * employee is direct.
 *
 * Registered itself for the `locations` module, a center's own events
 * (`location.*`, the project removal of 2026-12-09 merged ProjectRecipients
 * in here): the person the center moved away from hears it too, and
 * Managers watch. Decisions on the responsible's appointment go straight to
 * whoever made it and to the program manager; a refusal is important for
 * them, and reaches the top level when a program manager is the one
 * refusing.
 *
 * Risks (Y-13) and indicators/targets (Y-16) extend it for their own records,
 * whose `proposal_location_id` names the center, and bring their own
 * watchers.
 */
class LocationOwnedRecipients extends ModuleRecipients
{
    /**
     * The answers to a responsible's appointment, recorded on the center by
     * `Assignment`.
     *
     * @var list<string>
     */
    private const array AssignmentDecisions = [
        'location.assignment_acknowledged',
        'location.assignment_rejected',
        'location.assignment_unblocked',
    ];

    public function directEmployeeIds(Activity $activity): array
    {
        $direct = [
            ProposalLocation::ownerEmployeeIdFor($this->locationIdOf($activity)),
            ...$this->idsFromProperty($activity, 'employee_ids'),
        ];

        if (! $this->isAboutLocation($activity)) {
            return $this->uniqueIds($direct);
        }

        return $this->uniqueIds([
            ...$direct,
            $this->changedFrom($activity, 'responsible_employee_id'),
            ...($this->isAssignmentDecision($activity) ? $this->programManagerEmployeeIds($activity) : []),
            ...$this->topLevelEmployeeIds($activity),
        ]);
    }

    public function directUserIds(Activity $activity): array
    {
        return $this->isAssignmentDecision($activity) ? $this->uniqueIds([$activity->properties['assigned_by'] ?? null]) : [];
    }

    public function assignedEmployeeIds(Activity $activity): array
    {
        return $activity->event === 'location.owner_changed'
            ? $this->uniqueIds([$this->changedTo($activity, 'responsible_employee_id')])
            : [];
    }

    public function watcherRoles(Activity $activity): array
    {
        return $this->isAboutLocation($activity) ? ['Managers'] : [];
    }

    public function priority(Activity $activity): NotificationPriority
    {
        return $activity->event === 'location.assignment_rejected'
            ? NotificationPriority::Important
            : parent::priority($activity);
    }

    /**
     * The center an activity is about: the subject itself, or the center
     * its record (a risk, an indicator) hangs off.
     */
    private function locationIdOf(Activity $activity): mixed
    {
        if ($this->isAboutLocation($activity)) {
            return $activity->subject_id;
        }

        $class = Relation::getMorphedModel($activity->subject_type);

        return $class === null ? null : $class::query()->whereKey($activity->subject_id)->value('proposal_location_id');
    }

    private function isAboutLocation(Activity $activity): bool
    {
        return $activity->subject_type === (new ProposalLocation)->getMorphClass();
    }

    private function isAssignmentDecision(Activity $activity): bool
    {
        return in_array($activity->event, self::AssignmentDecisions, true);
    }

    /**
     * Program managers (those named in programs.manager_id) have nobody above
     * them but the top level, so the top level hears only when one of them
     * refuses being put in charge — never about an acknowledgement or any
     * other refusal.
     *
     * @return list<int>
     */
    private function topLevelEmployeeIds(Activity $activity): array
    {
        if ($activity->event !== 'location.assignment_rejected') {
            return [];
        }

        $rejecters = $this->idsFromProperty($activity, 'employee_ids');

        if (! Program::query()->whereIn('manager_id', $rejecters)->exists()) {
            return [];
        }

        return HrContract::topLevelEmployeeIds();
    }

    /**
     * The manager of the center's program (programs.manager_id).
     *
     * @return list<int>
     */
    private function programManagerEmployeeIds(Activity $activity): array
    {
        $managerId = $activity->program_id === null ? null : Program::query()->whereKey($activity->program_id)->value('manager_id');

        return $this->uniqueIds([$managerId]);
    }
}
