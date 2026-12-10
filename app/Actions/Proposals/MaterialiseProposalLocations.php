<?php

declare(strict_types=1);

namespace App\Actions\Proposals;

use App\Models\HrCity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Support\MaterialisationResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Complete every location row of an approved proposal (contracts.md §6,
 * W-34a slice 2, D-62, Y-17). ApproveProposal calls it inside its own
 * transaction, after the proposal row is locked.
 *
 * Y-17: nothing is created and nothing is linked. A place IS a row (D-93),
 * and since 2026-12-09 a center has no status or dates of its own: it
 * follows its proposal (LocationState). So nothing is written here either;
 * the pass checks that somebody answers for each row and sorts them.
 *
 * What the result reports, and why each list exists:
 * - **approved**: the responsible has accepted, so the center is funded
 *   with this approval and waits only for MEAL's report template.
 * - **waiting for its owner**: the responsible has not answered yet. The
 *   center is funded the moment they accept.
 * - **waiting for its program**: the row names no program. Its pending
 *   request already blocks the approval through `locations_complete`, so
 *   here it is only reported.
 *
 * A row whose responsible has rejected the appointment, or that was
 * stopped, is in no list; ApproveProposal reports it under `skipped`. A
 * second run reports the same and writes nothing.
 */
final class MaterialiseProposalLocations
{
    public function handle(Proposal $proposal, int $actorId): MaterialisationResult
    {
        $result = DB::transaction(function () use ($proposal): MaterialisationResult {
            $locked = Proposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            Gate::authorize('approve', $locked);

            $approved = [];
            $waitingForOwner = [];
            $waitingForProgram = [];
            // Only a grant funds a center: before the donor approves, an
            // accepted center is in no list, and nothing moves either way.
            $funded = $locked->status->isApprovedByDonor();

            foreach ($this->rows($locked) as $row) {
                if ($row->program_id === null) {
                    $waitingForProgram[] = $row->id;

                    continue;
                }

                $this->assertOwnable($row);

                if ($row->isOwnerRejected() || $row->hasStopped()) {
                    continue;
                }

                if (! $row->isAssignmentAcknowledged('responsible_employee_id')) {
                    $waitingForOwner[] = $row->id;
                } elseif ($funded) {
                    $approved[] = $row->id;
                }
            }

            return new MaterialisationResult($approved, $waitingForOwner, $waitingForProgram, []);
        });

        $proposal->unsetRelation('locations');

        return $result;
    }

    /**
     * What handle() would do, for the approve modal: the rows that would be
     * approved, those waiting for their responsible and those waiting for a
     * program. Reads only.
     */
    public function preview(Proposal $proposal): MaterialisationResult
    {
        Gate::authorize('view', $proposal);

        $approved = [];
        $waitingForOwner = [];
        $waitingForProgram = [];

        foreach ($this->rows($proposal) as $row) {
            if ($row->program_id === null) {
                $waitingForProgram[] = $row->id;

                continue;
            }

            if ($row->isOwnerRejected() || $row->hasStopped()) {
                continue;
            }

            $row->isAssignmentAcknowledged('responsible_employee_id')
                ? $approved[] = $row->id
                : $waitingForOwner[] = $row->id;
        }

        return new MaterialisationResult($approved, $waitingForOwner, $waitingForProgram, []);
    }

    /**
     * The proposal's rows still to complete, in the order the form shows
     * them, with what the checks below read already loaded.
     *
     * @return list<ProposalLocation>
     */
    private function rows(Proposal $proposal): array
    {
        return array_values(
            $proposal->locations()
                ->with(['centers', 'ownerAssignment'])
                ->orderBy('sort')
                ->orderBy('id')
                ->get()
                ->all()
        );
    }

    /**
     * Somebody must be able to answer for the row: its responsible, or the
     * manager of its program. With neither, the approval is refused before
     * anything is written — the same gate the project's owner check was.
     *
     * @throws ValidationException under `locations_complete`
     */
    private function assertOwnable(ProposalLocation $row): void
    {
        if ($row->responsible_employee_id !== null) {
            return;
        }

        if (Program::query()->whereKey($row->program_id)->whereNotNull('manager_id')->exists()) {
            return;
        }

        throw ValidationException::withMessages([
            'locations_complete' => __('proposals.location_owner_required', [
                'city' => HrCity::query()->find($row->city_id)?->name ?? '#'.$row->city_id,
            ]),
        ]);
    }
}
