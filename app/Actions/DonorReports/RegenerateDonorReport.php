<?php

declare(strict_types=1);

namespace App\Actions\DonorReports;

use App\Models\DonorReport;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Compose a donor report again from today's validated figures, as a new row
 * with version + 1 (same agreement, type and period). The old version stays
 * as it was; a submitted report is never regenerated (contracts §14.3).
 *
 * - Who: `regenerate` on the report (`reports.aggregate`, not submitted) and
 *   proposal visibility or responsibility for this narrative report.
 * - The period is kept as saved, even if the grant dates changed since.
 */
final class RegenerateDonorReport
{
    public function __construct(
        private readonly ComposeDonorReport $composer,
        private readonly ComposeSpecialDonorReport $specialComposer,
    ) {}

    /**
     * @throws ValidationException proposal_required, self_funded, already_submitted
     */
    public function handle(DonorReport $report, User $actor): DonorReport
    {
        Gate::forUser($actor)->authorize('regenerate', $report);

        if ($report->isSpecial()) {
            return $this->special($report, $actor);
        }

        $proposalId = (int) $report->donorProposal()->value('proposal_id');
        $proposal = $this->composer->eligibleProposal($proposalId, $actor);
        $snapshot = $this->composer->snapshot($proposal, $report->period_type, $report->period_start, $report->period_end, $actor);

        return SaveDonorReportSnapshot::insertNextVersion($report->donor_proposal_id, [
            'title' => $report->title,
            'type' => $report->type,
            'audience' => $report->audience,
            'period_type' => $report->period_type,
            'period_start' => $report->period_start->toDateString(),
            'period_end' => $report->period_end->toDateString(),
            'due_on' => $report->due_on->toDateString(),
            'snapshot' => $snapshot,
            'responsible_employee_id' => $report->responsible_employee_id,
            'notes' => $report->notes,
        ], $this->notSubmitted($report));
    }

    /**
     * A special report (2026-12-09) is composed again with the program,
     * proposals, months and choices it was saved with, in the same series.
     * Months a grant no longer covers (its end moved earlier) are cut, not
     * refused.
     */
    private function special(DonorReport $report, User $actor): DonorReport
    {
        $old = $report->snapshot;
        $proposalIds = array_values(array_map(fn (array $block): int => (int) $block['header']['proposal_id'], $old['proposals']));
        $snapshot = $this->specialComposer->handle(
            $actor,
            (int) ($report->program_id ?? $old['program']['id']),
            $proposalIds,
            substr((string) $old['period']['start'], 0, 7),
            substr((string) $old['period']['end'], 0, 7),
            $old['settings'],
            clipMonths: true,
        );
        // The version stays on its lead agreement; the pivot follows the agreements the new figures came from.
        $agreementIds = [
            (int) $report->donor_proposal_id,
            ...array_map(fn (array $block): int => (int) $block['header']['agreement_id'], $snapshot['proposals']),
        ];

        return DB::transaction(function () use ($report, $snapshot, $agreementIds): DonorReport {
            $next = SaveDonorReportSnapshot::insertNextVersion($report->donor_proposal_id, [
                'program_id' => $report->program_id,
                'series' => $report->series,
                'title' => $report->title,
                'type' => $report->type,
                'audience' => $report->audience,
                'period_type' => $report->period_type,
                'period_start' => $report->period_start->toDateString(),
                'period_end' => $report->period_end->toDateString(),
                'due_on' => $report->due_on->toDateString(),
                'snapshot' => $snapshot,
                'responsible_employee_id' => $report->responsible_employee_id,
                'notes' => $report->notes,
            ], $this->notSubmitted($report));

            SaveSpecialDonorReport::attachAgreements($next, $agreementIds);

            return $next->fresh();
        });
    }

    private function notSubmitted(DonorReport $report): Closure
    {
        return function () use ($report): void {
            if (DonorReport::query()->whereKey($report->id)->lockForUpdate()->value('submitted_on') !== null) {
                throw ValidationException::withMessages(['report' => __('donor_reports.already_submitted')]);
            }
        };
    }
}
