<?php

declare(strict_types=1);

namespace App\Actions\Locations;

use App\Actions\Proposals\SaveProposal;
use App\Enums\ProposalKind;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Support\Locations\CenterSaveOutcome;
use App\Support\ProposalLocationRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Delete a center of a proposal from the Centers page (spec 2026-12-09
 * §3.3): the proposal's set of rows without this one goes to
 * `SaveProposal::handle()` under the proposal's lock, exactly as the form
 * drops a row. So a row with targets, risks, a schedule, a report
 * template, tasks or files is refused with the form's own message, the last row of a
 * proposal cannot go, and the change is recorded once on the proposal.
 *
 * A center of a proposal the donor approved is never deleted: it is
 * stopped (`StopLocation`), and this action says so. The `$reason` is kept
 * for the page's single call shape; a delete raises no change request.
 */
final class DeleteCenter
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(ProposalLocation $row, User $actor, ?string $reason = null): CenterSaveOutcome
    {
        $proposal = Proposal::query()->findOrFail((int) $row->proposal_id);

        self::authorize($actor, $proposal);
        self::refuseWhenApproved($proposal);

        DB::transaction(function () use ($proposal, $row, $actor): void {
            $locked = Proposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            self::refuseWhenApproved($locked);

            self::authorize($actor, $locked);

            $current = SaveCenter::rowOf($locked, (int) $row->getKey());
            $rows = SaveCenter::rowsOf($locked);
            unset($rows[$current->id]);

            try {
                app(SaveProposal::class)->handle($locked, [...SaveCenter::detailsOf($locked), 'locations' => array_values($rows)], $actor);
            } catch (ValidationException $exception) {
                throw SaveCenter::onTheCenter($exception, null);
            }
        });

        return new CenterSaveOutcome(null, null);
    }

    /**
     * Whether the actor may delete the center, so the page shows Delete only
     * when it would work: whoever may change its proposal's rows, only while
     * the donor has not approved the proposal, never the proposal's last
     * center, and never a center that carries targets, risks, a schedule,
     * a report template, tasks or files (ProposalLocationRows::rowInUseReason()).
     */
    public static function canDelete(User $actor, ProposalLocation $row): bool
    {
        $proposal = $row->proposal_id === null ? null : Proposal::query()->find($row->proposal_id);

        return $proposal !== null
            && ! $proposal->status->isApprovedByDonor()
            && SaveCenter::mayEditRowsOf($actor, $proposal)
            && $proposal->locations()->whereKeyNot($row->getKey())->exists()
            && ProposalLocationRows::rowInUseReason($row) === null;
    }

    /**
     * Refuse anyone who may not change this proposal's rows: a payroll
     * proposal has none to change, and a delete happens only before the
     * donor's approval, so it needs `view` and `editDetails`.
     *
     * @throws AuthorizationException
     */
    private static function authorize(User $actor, Proposal $proposal): void
    {
        if ($proposal->kind === ProposalKind::Payroll) {
            throw new AuthorizationException;
        }

        Gate::forUser($actor)->authorize('view', $proposal);
        Gate::forUser($actor)->authorize($proposal->status->isApprovedByDonor() ? 'requestChange' : 'editDetails', $proposal);
    }

    /**
     * @throws ValidationException
     */
    private static function refuseWhenApproved(Proposal $proposal): void
    {
        if ($proposal->status->isApprovedByDonor()) {
            throw ValidationException::withMessages(['center' => __('centers.crud.stop_instead')]);
        }
    }
}
