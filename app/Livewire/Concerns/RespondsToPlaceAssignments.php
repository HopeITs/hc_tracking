<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Enums\AssignmentStatus;
use App\Models\Assignment;
use App\Models\ProposalLocation;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * "You are asked to be responsible for this center: Accept / Decline", shown
 * to that person on the pages they actually open (the proposal and its
 * report template). Until they accept, the center waits for them
 * (`LocationState::WaitingForResponsible`) and its template lines cannot be
 * confirmed (user report 2026-12-07).
 *
 * Accept acknowledges at once. Decline asks for a reason in a small dialog
 * on the same page (the center has no page of its own any more, spec
 * 2026-12-09). Opening the page marks the person's pending requests as seen,
 * and a notification link `?respond=reject&center={id}` opens the decline
 * dialog for that center, only for its responsible.
 *
 * The page provides placeAssignmentProposalIds() and may override
 * placeAssignmentAnswered() to drop its own cached figures.
 *
 * @property-read Collection<int, array{assignment: Assignment|null, row: ProposalLocation, label: string, assigner: string|null}> $myPlaceAssignments  #[Computed] myPlaceAssignments()
 */
trait RespondsToPlaceAssignments
{
    /**
     * Deep link from a notification: `reject` opens the decline dialog for
     * the center named by `?center=`, then clears itself.
     */
    #[Url(as: 'respond', except: '')]
    public string $respond = '';

    public bool $showPlaceDecline = false;

    #[Locked]
    public ?int $decliningPlaceId = null;

    public string $placeDeclineNote = '';

    /**
     * The proposals whose places this page asks about.
     *
     * @return list<int>
     */
    abstract protected function placeAssignmentProposalIds(): array;

    /**
     * Mark the person's pending requests on this page as seen, and open the
     * decline dialog a notification link asked for.
     */
    public function mountRespondsToPlaceAssignments(): void
    {
        foreach ($this->myPlaceAssignments as $item) {
            $item['assignment']?->markSeen();
        }

        $centerId = filter_var(request()->query('center'), FILTER_VALIDATE_INT);

        if ($this->respond === 'reject' && $centerId !== false) {
            $item = $this->myPlaceAssignments->first(fn (array $item): bool => $item['row']->id === $centerId && $item['assignment'] !== null);

            if ($item !== null) {
                $this->openPlaceDecline($centerId);
            }
        }

        $this->respond = '';
    }

    /**
     * The centers of this page's proposals that wait for the signed-in
     * person to accept being their responsible: not accepted and not
     * declined yet. The request record may be missing (a place rebuilt
     * without one, user report 2026-12-07); the center still waits, so it is
     * still offered. Only open centers are asked about (`ProposalLocation::open()`):
     * a center that is stopped, ended or on a rejected proposal needs no
     * answer, so it is neither shown nor marked seen.
     *
     * @return Collection<int, array{assignment: Assignment|null, row: ProposalLocation, label: string, assigner: string|null}>
     */
    #[Computed]
    public function myPlaceAssignments(): Collection
    {
        $employeeId = Auth::user()?->employee_id;
        $proposalIds = $this->placeAssignmentProposalIds();

        if ($employeeId === null || $proposalIds === []) {
            return collect();
        }

        $items = collect();
        $rows = ProposalLocation::query()
            ->whereIn('proposal_id', $proposalIds)
            ->where('responsible_employee_id', $employeeId)
            ->open()
            ->with(['city', 'program', 'centers', 'ownerAssignment.assigner'])
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            if (! $row->isWaitingForResponsible()) {
                continue;
            }

            $assignment = $row->ownerAssignment;
            $items->push([
                'assignment' => $assignment !== null && $assignment->status === AssignmentStatus::Pending && (int) $assignment->employee_id === (int) $employeeId ? $assignment : null,
                'row' => $row,
                'label' => $row->label(),
                'assigner' => $assignment?->assigner?->name,
            ]);
        }

        return $items;
    }

    /**
     * Accept one of those centers. With no request on record, one is opened
     * for the responsible and accepted at once, so the center never stays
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
     * Open the decline dialog for one of the person's pending centers. Only
     * a request on record can be declined: the reason is kept on it.
     */
    public function openPlaceDecline(int $rowId): void
    {
        $item = $this->myPlaceAssignments->first(fn (array $item): bool => $item['row']->id === $rowId);
        abort_if($item === null || $item['assignment'] === null, 404);
        Gate::authorize('respond', $item['assignment']);

        $this->resetValidation();
        $this->decliningPlaceId = $rowId;
        $this->placeDeclineNote = '';
        $this->showPlaceDecline = true;
    }

    public function closePlaceDecline(): void
    {
        $this->showPlaceDecline = false;
        $this->decliningPlaceId = null;
        $this->placeDeclineNote = '';
        $this->resetValidation();
    }

    /**
     * Decline being responsible, with a reason. Authorized again here: the
     * dialog may have been open for a while.
     */
    public function declinePlaceAssignment(): void
    {
        unset($this->myPlaceAssignments);
        $item = $this->decliningPlaceId === null
            ? null
            : $this->myPlaceAssignments->first(fn (array $item): bool => $item['row']->id === $this->decliningPlaceId);
        abort_if($item === null || $item['assignment'] === null, 404);

        /** @var User $user */
        $user = Auth::user();
        Gate::authorize('respond', $item['assignment']);

        $this->placeDeclineNote = trim($this->placeDeclineNote);
        $validated = $this->validate([
            'placeDeclineNote' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'placeDeclineNote.required' => __('centers.decline.reason_required'),
            'placeDeclineNote.min' => __('centers.decline.reason_required'),
        ]);

        $item['assignment']->reject($user, $validated['placeDeclineNote']);

        $this->closePlaceDecline();
        unset($this->myPlaceAssignments);
        $this->placeAssignmentAnswered();

        Flux::toast(variant: 'success', text: __('centers.decline.done', ['place' => $item['label']]));
    }

    /**
     * The inbox changed (a poll, a push, or an answer given from the bell):
     * re-read the pending requests.
     */
    #[On('notification-received')]
    public function refreshPlaceAssignments(): void
    {
        unset($this->myPlaceAssignments);
    }

    /**
     * Drop whatever the page derived from the places' answers.
     */
    protected function placeAssignmentAnswered(): void {}
}
