<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Enums\AssignmentStatus;
use App\Enums\ProjectStatus;
use App\Models\Assignment;
use App\Models\ProposalLocation;
use App\Notifications\SubjectLinks;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;

/**
 * "You are asked to be responsible for this place: Accept / Decline", shown
 * to that person on the pages they actually open (the proposal and its
 * report template). Until they accept, the place stays a draft and its
 * template lines cannot be confirmed (user report 2026-12-07: the program
 * manager had no notification and no place that led to the answer).
 *
 * Accept acknowledges here; Decline needs a reason, so it opens the
 * existing dialog on the place's page (?respond=reject).
 *
 * The page provides placeAssignmentProposalIds() and may override
 * placeAssignmentAnswered() to drop its own cached figures.
 *
 * @property-read Collection<int, array{assignment: Assignment|null, row: ProposalLocation, label: string, assigner: string|null, declineUrl: string|null}> $myPlaceAssignments  #[Computed] myPlaceAssignments()
 */
trait RespondsToPlaceAssignments
{
    /**
     * The proposals whose places this page asks about.
     *
     * @return list<int>
     */
    abstract protected function placeAssignmentProposalIds(): array;

    /**
     * The places of this page's proposals that wait for the signed-in
     * person to accept being their responsible: a draft place they are
     * responsible for, not yet accepted and not declined. The request record
     * may be missing (a place rebuilt without one, user report 2026-12-07);
     * the place still waits, so it is still offered.
     *
     * @return Collection<int, array{assignment: Assignment|null, row: ProposalLocation, label: string, assigner: string|null, declineUrl: string|null}>
     */
    #[Computed]
    public function myPlaceAssignments(): Collection
    {
        $employeeId = Auth::user()?->employee_id;
        $proposalIds = $this->placeAssignmentProposalIds();

        if ($employeeId === null || $proposalIds === []) {
            return collect();
        }

        $links = app(SubjectLinks::class);
        $items = collect();
        $rows = ProposalLocation::query()
            ->whereIn('proposal_id', $proposalIds)
            ->where('responsible_employee_id', $employeeId)
            ->where('status', ProjectStatus::Draft->value)
            ->with(['city', 'program', 'centers', 'ownerAssignment.assigner'])
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            if ($row->isOwnerRejected() || $row->isAssignmentAcknowledged('responsible_employee_id')) {
                continue;
            }

            $assignment = $row->ownerAssignment;
            $url = $links->routeFor('proposal_location', $row->id);
            $items->push([
                'assignment' => $assignment !== null && $assignment->status === AssignmentStatus::Pending && $assignment->employee_id === $employeeId ? $assignment : null,
                'row' => $row,
                'label' => $row->label(),
                'assigner' => $assignment?->assigner?->name,
                'declineUrl' => $url === null ? null : $url.'?respond=reject',
            ]);
        }

        return $items;
    }

    /**
     * Accept one of those places. With no request on record, one is opened
     * for the responsible and accepted at once, so the place never stays
     * stuck for want of a record nobody can see.
     */
    public function acceptPlaceAssignment(int $rowId): void
    {
        $item = $this->myPlaceAssignments->first(fn (array $item): bool => $item['row']->id === $rowId);

        if ($item === null) {
            return;
        }

        $assignment = $item['assignment'] ?? $item['row']->assignments()->create([
            'field' => 'responsible_employee_id',
            'employee_id' => (int) Auth::user()->employee_id,
            'assigned_by' => null,
            'status' => AssignmentStatus::Pending,
        ]);

        Gate::authorize('respond', $assignment);
        $assignment->acknowledge(Auth::user());

        unset($this->myPlaceAssignments);
        $this->placeAssignmentAnswered();

        Flux::toast(variant: 'success', text: __('places.assignment.accepted', ['place' => $item['label']]));
    }

    /**
     * Drop whatever the page derived from the places' status.
     */
    protected function placeAssignmentAnswered(): void {}
}
