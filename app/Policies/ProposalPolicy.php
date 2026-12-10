<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalReviewer;
use App\Models\User;
use App\Support\Slots;

class ProposalPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('proposals.view');
    }

    /**
     * Determine whether the user can view the model: proposals.view holders;
     * proposals.view-funded holders once the donor has approved it (the
     * delivery roles, where its centers are seen); the people asked to review
     * it (T07); and the people answering for one of its centers. None of these
     * grants a permission: the money on the page stays behind its own.
     */
    public function view(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.view')
            || ($user->can('proposals.view-funded') && $this->isApprovedByDonor($proposal))
            || $this->isReviewer($user, $proposal)
            || $this->answersForACenter($user, $proposal);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('proposals.create');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.update') || $this->answersForACenter($user, $proposal);
    }

    /**
     * Determine whether the user can open and save Edit details: update
     * holders, plus roles granted proposals.edit-details, which never moves
     * a status. The save keeps its own approved-proposal locks.
     */
    public function editDetails(User $user, Proposal $proposal): bool
    {
        return $this->update($user, $proposal) || $user->can('proposals.edit-details');
    }

    /**
     * Determine whether the user can move the proposal to a status.
     *
     * The transition table, not this ability, decides which moves exist. A
     * center's responsible may carry the proposal along its steps, but
     * closing it as rejected stays with the holders of proposals.update.
     */
    public function transition(User $user, Proposal $proposal, ProposalStatus $to): bool
    {
        if ($user->can('proposals.update')) {
            return true;
        }

        return $to !== ProposalStatus::Rejected && $this->answersForACenter($user, $proposal);
    }

    /**
     * Determine whether the user can add or remove reviewers.
     */
    public function manageReviewers(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.manage-reviewers');
    }

    /**
     * Determine whether the user can mark a review row as seen or edit its
     * note: only the row's own person. A user with no HR employee never
     * matches a row.
     */
    public function markReviewed(User $user, Proposal $proposal, ProposalReviewer $reviewer): bool
    {
        return $user->employee_id !== null
            && $reviewer->proposal_id === $proposal->id
            && $reviewer->employee_id === (int) $user->employee_id;
    }

    /**
     * Determine whether the user can attach a need assessment: proposal
     * editors, or a reviewer of this proposal who may create results (MEAL).
     */
    public function uploadNeedAssessment(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.update') || ($user->roleGrants('results.create') && $this->isReviewer($user, $proposal));
    }

    /**
     * Determine whether the user can record the donor's approval (D-70): only
     * the holders of proposals.approve, which is the Public Relations Manager.
     */
    public function approve(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.approve');
    }

    /**
     * Determine whether the user can ask for a change to an approved
     * proposal (Y-09, D-89): holders of proposals.update, and only once the
     * donor has approved it. No new permission.
     */
    public function requestChange(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.update') && $proposal->status->isApprovedByDonor();
    }

    /**
     * Determine whether the user can review a change request in a slot
     * (Y-09, D-89a): their HR employee holds that slot right now (Slots).
     * Holding the slot is the right; no permission grants it.
     */
    public function reviewChange(User $user, Proposal $proposal, string $slot): bool
    {
        return in_array($slot, ProposalChangeRequest::ReviewSlots, true)
            && $user->employee_id !== null
            && (int) $user->employee_id === Slots::holderOf($slot);
    }

    /**
     * Determine whether the user can approve or reject a change request
     * (Y-09, D-89a, D-70): the holders of proposals.approve, the PR Manager.
     */
    public function decideChange(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.approve');
    }

    /**
     * Determine whether the user can withdraw a change request: only the
     * person who asked for it (Y-09).
     */
    public function withdrawChange(User $user, Proposal $proposal, ProposalChangeRequest $changeRequest): bool
    {
        return $changeRequest->proposal_id === $proposal->id && $changeRequest->requested_by === $user->id;
    }

    /**
     * Determine whether the user can correct a rejected or completed status.
     */
    public function correctStatus(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.correct-status');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Proposal $proposal): bool
    {
        return $user->can('proposals.delete');
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Proposal $proposal): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Proposal $proposal): bool
    {
        return false;
    }

    /**
     * Whether the user answers for one of the proposal's centers: the
     * center's responsible is the proposal's owner (contracts §15.2), so the
     * steps the proposal puts on them are theirs to do (user decision
     * 2026-11-12). Recording the donor's decision stays with
     * proposals.approve (D-70).
     */
    private function answersForACenter(User $user, Proposal $proposal): bool
    {
        if ($user->employee_id === null || $proposal->getKey() === null) {
            return false;
        }

        $proposalId = (int) $proposal->getKey();

        return in_array((int) $user->employee_id, $this->ownerIds($proposalId), true);
    }

    /**
     * The responsible employee ids of a proposal's centers, read once per
     * request (a page asks the policy once per listed center).
     *
     * @return list<int>
     */
    private function ownerIds(int $proposalId): array
    {
        static $cache = [];
        $request = spl_object_id(request());

        return $cache[$request][$proposalId] ??= Proposal::ownerEmployeeIdsFor([$proposalId])[$proposalId] ?? [];
    }

    /**
     * Whether the donor has approved the proposal (approved, active, final
     * reports or completed). A proposal read without its status (a narrow
     * select for a link) has it read once from the database rather than
     * failing on the missing attribute.
     */
    private function isApprovedByDonor(Proposal $proposal): bool
    {
        if (array_key_exists('status', $proposal->getAttributes())) {
            return $proposal->status->isApprovedByDonor();
        }

        if ($proposal->getKey() === null) {
            return false;
        }

        $status = Proposal::query()->whereKey($proposal->getKey())->value('status');

        return $status instanceof ProposalStatus && $status->isApprovedByDonor();
    }

    /**
     * Whether the user's HR employee reviews any stage of the proposal.
     * Read on every request, never cached on a component. A list that eager
     * loads `reviewers` (narrowed to the viewer's rows is enough) is read from
     * memory, so checking each card costs no query.
     */
    private function isReviewer(User $user, Proposal $proposal): bool
    {
        if ($user->employee_id === null) {
            return false;
        }

        if ($proposal->relationLoaded('reviewers')) {
            return $proposal->reviewers->contains('employee_id', $user->employee_id);
        }

        return $proposal->reviewers()->where('employee_id', $user->employee_id)->exists();
    }
}
