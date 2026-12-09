<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\DonorReportType;
use App\Models\DonorReport;
use App\Models\User;

/**
 * Donor reports (contracts §14.3). The responsible person is the employee
 * named on the report (`responsible_employee_id` = the user's
 * `employee_id`, both known); they can deliver it without any money
 * permission. A submitted report is frozen.
 */
class DonorReportPolicy
{
    /**
     * Open the register of donor reports: anyone who may view one, or the
     * responsible person on at least one.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('funding-agreements.view') || $user->can('reports.aggregate') || $user->hasReportingDuties();
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, DonorReport $donorReport): bool
    {
        return $user->can('funding-agreements.view') || $user->can('reports.aggregate') || $donorReport->isResponsible($user);
    }

    /**
     * Mark the report as submitted to its reader.
     */
    public function submit(User $user, DonorReport $donorReport): bool
    {
        return $donorReport->isResponsible($user) || $user->can('funding-agreements.update');
    }

    /**
     * Name who delivers the report: agreement editors and report compilers,
     * while the report is not submitted (a submitted report is frozen).
     */
    public function assign(User $user, DonorReport $donorReport): bool
    {
        return ! $donorReport->isSubmitted()
            && ($user->can('funding-agreements.update') || $user->can('reports.aggregate'));
    }

    /**
     * Attach a delivered report file.
     */
    public function uploadFile(User $user, DonorReport $donorReport): bool
    {
        return $this->submit($user, $donorReport);
    }

    /**
     * Remove a delivered report file.
     */
    public function deleteFile(User $user, DonorReport $donorReport): bool
    {
        return $this->submit($user, $donorReport);
    }

    /**
     * Download a delivered report file.
     */
    public function downloadFile(User $user, DonorReport $donorReport): bool
    {
        return $donorReport->isResponsible($user) || $user->can('funding-agreements.view');
    }

    /**
     * Compose a new version from today's validated figures. Only a composed
     * report that has not gone out can be regenerated.
     */
    public function regenerate(User $user, DonorReport $donorReport): bool
    {
        if ($user->cannot('reports.aggregate') || ! $donorReport->isComposed() || $donorReport->isSubmitted()) {
            return false;
        }

        // A special report covers several proposals: each must be visible.
        if ($donorReport->isSpecial()) {
            // A report saved with its Finance part is rebuilt only by someone who may see money, so the part is never dropped quietly.
            if (in_array('finance', $donorReport->snapshot['settings']['parts'] ?? [], true) && $user->cannot('funding-agreements.view')) {
                return false;
            }

            $proposals = $donorReport->agreements()->with('proposal')->get()->pluck('proposal');

            return $proposals->isNotEmpty() && $proposals->every(fn ($proposal): bool => $proposal !== null && $user->can('view', $proposal));
        }

        $proposal = $donorReport->donorProposal?->proposal;

        return ($proposal !== null && $user->can('view', $proposal))
            || ($donorReport->type === DonorReportType::Narrative && $donorReport->isResponsible($user));
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, DonorReport $donorReport): bool
    {
        return $user->can('funding-agreements.update') && ! $donorReport->isSubmitted();
    }
}
