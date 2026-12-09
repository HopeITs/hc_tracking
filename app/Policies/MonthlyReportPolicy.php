<?php

declare(strict_types=1);

namespace App\Policies;

use App\Actions\MonthlyReports\DeleteMonthlyReport;
use App\Enums\MonthlyReportStatus;
use App\Enums\ReopenRequestStatus;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportReopenRequest;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\MealCoverage;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\TemplateDirectory;

/**
 * Who does what on a monthly report (contracts §13.1 items 6 and 9).
 *
 * - Preparer side (D-84): a report writer who is the responsible employee of
 *   a location row of one of the template's proposals at its place, or a
 *   supervisor of one (MonthlyReportPreparers). They open, fill, submit,
 *   delete a never-submitted draft and request a reopen.
 * - Two-step approval (Rami's answers, 2026-12-04). A sent report goes to
 *   the place's MEAL officer (MealCoverage::officerForPlace()): he fills the
 *   MEAL part, then approves it or returns it to the center. It then waits
 *   for the MEAL Manager slot holder, who gives the final approval or
 *   returns it to the officer. Where the officer is the MEAL Manager himself,
 *   or a report was sent before its governorate had an officer (or while
 *   its officer cannot approve), the MEAL Manager (or, with no slot holder,
 *   any MEAL role holder) does both in one approval. Whoever gave the
 *   officer approval never also gives the final one. Never the preparer or
 *   submitter, never the General Manager.
 * - Program manager: after the final approval, marks it seen and leaves notes.
 * - Send: only the template's main filler (fillers fill; with no stored
 *   main filler any preparer sends, so old templates never get stuck).
 * - Reopen decider (D-09a): a reports.reopen holder who holds the MEAL
 *   Manager slot, else, while the slot is vacant, an active Public Relations
 *   Manager. Never the requester or the preparer.
 *
 * Super Admin validates any report but their own (the queue shows every place).
 */
class MonthlyReportPolicy
{
    public function __construct(
        private MonthlyReportPreparers $preparers,
    ) {}

    public function viewAny(User $user): bool
    {
        return $user->can('reports.view');
    }

    /**
     * Read-only access to any monthly report, and to the reports of a
     * template the MEAL Manager added the user to as "Reads only" or
     * "Comments only".
     */
    public function view(User $user, MonthlyReport $monthlyReport): bool
    {
        return $user->can('reports.view')
            || TemplateDirectory::watchedBy($user)->whereKey($monthlyReport->report_template_id)->exists();
    }

    /**
     * Whether the user may open (prepare) a month of the template. A list
     * that checks many templates passes their responsibles, read once with
     * MonthlyReportPreparers::responsiblesByTemplate(), so the rule stays
     * here and costs no query per template.
     *
     * @param  list<int>|null  $responsibles
     */
    public function open(User $user, ReportTemplate $template, ?array $responsibles = null): bool
    {
        return $user->can('reports.create') && ($responsibles === null
            ? $this->preparers->isPreparer($user, $template)
            : $this->preparers->isPreparerAmong($user, $responsibles) || $this->preparers->isFiller($user, $template));
    }

    /**
     * Fill the manager's lines, activities, answers and files of a draft.
     */
    public function update(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status === MonthlyReportStatus::Draft
            && $user->can('reports.update')
            && $this->isPreparerSide($user, $monthlyReport);
    }

    /**
     * Fill or mark not measured the MEAL lines while the report is with the
     * MEAL officer (D-48a); once he approved it they are locked.
     */
    public function fillMealLines(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->atOfficerStep($monthlyReport) && $this->actsAsOfficer($user, $monthlyReport);
    }

    /**
     * The MEAL officer's approval: the report moves on to the MEAL Manager.
     * Not offered where the MEAL Manager acts as the officer (his approval is
     * final, `validate`).
     */
    public function approveAsOfficer(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->atOfficerStep($monthlyReport)
            && ! $this->managerIsOfficer($monthlyReport)
            && $this->isOfficer($user, $monthlyReport);
    }

    /**
     * The MEAL Manager sends an officer-approved report back to the officer.
     * Never the one who gave the officer approval.
     */
    public function returnToOfficer(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status === MonthlyReportStatus::Submitted
            && $monthlyReport->officer_approved_at !== null
            && $this->signsOffOfficerApproval($user, $monthlyReport);
    }

    /**
     * The program manager marks an approved report seen.
     */
    public function markSeenAsProgramManager(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status === MonthlyReportStatus::Validated
            && $monthlyReport->program_manager_seen_at === null
            && $this->isProgramManager($user, $monthlyReport);
    }

    /**
     * The program manager leaves a note on an approved report.
     */
    public function addNote(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status === MonthlyReportStatus::Validated
            && $this->isProgramManager($user, $monthlyReport);
    }

    /**
     * Only the template's main filler presses Send; the others fill. A
     * template with no stored main filler lets any preparer send.
     */
    public function submit(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->update($user, $monthlyReport)
            && $this->preparers->mayPressSend($user, $this->templateOf($monthlyReport));
    }

    /**
     * The final approval: the MEAL Manager once the officer approved (never
     * the one who gave that approval), or straight away where he acts as the
     * officer. The figures now count.
     */
    public function validate(User $user, MonthlyReport $monthlyReport): bool
    {
        if ($monthlyReport->status !== MonthlyReportStatus::Submitted) {
            return false;
        }

        return $monthlyReport->officer_approved_at !== null
            ? $this->signsOffOfficerApproval($user, $monthlyReport)
            : $this->managerIsOfficer($monthlyReport) && $this->actsAsOfficer($user, $monthlyReport);
    }

    /**
     * Return the report to the center: whoever acts as the officer, while it
     * is with him.
     */
    public function return(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->atOfficerStep($monthlyReport) && $this->actsAsOfficer($user, $monthlyReport);
    }

    /**
     * Ask for a validated report to be reopened. Whether a request is already
     * pending is checked by the action.
     */
    public function requestReopen(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status === MonthlyReportStatus::Validated
            && $user->can('reports.update')
            && $this->isPreparerSide($user, $monthlyReport);
    }

    /**
     * Grant or deny a pending reopen request of this report (D-09a).
     */
    public function decideReopen(User $user, MonthlyReport $monthlyReport, MonthlyReportReopenRequest $request): bool
    {
        if ($request->monthly_report_id !== $monthlyReport->id
            || $request->status !== ReopenRequestStatus::Pending
            || ! $user->can('reports.reopen')
            || $user->employee_id === null
            || in_array($user->id, [$request->requested_by, $monthlyReport->prepared_by], true)) {
            return false;
        }

        $slotHolder = MealCoverage::mealManagerEmployeeId();

        if ($slotHolder !== null) {
            return $user->employee_id === $slotHolder;
        }

        return $user->hasRole('Public Relations Manager')
            && MealCoverage::activeEmployeeIds([$user->employee_id]) !== [];
    }

    /**
     * Acknowledge a submitted or validated report for MEAL.
     */
    public function markSeen(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status !== MonthlyReportStatus::Draft
            && $user->can('reports.mark-seen')
            && $this->isValidator($user, $monthlyReport);
    }

    /**
     * Delete a draft that was never submitted (so it has no reopen request)
     * and that DeleteMonthlyReport would not refuse (a started month with
     * lines must be filled and sent), so the Delete button only shows where
     * it works.
     */
    public function delete(User $user, MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->submitted_at === null
            && $this->update($user, $monthlyReport)
            && DeleteMonthlyReport::refusal($monthlyReport) === null;
    }

    /**
     * A responsible of the template's rows at its place, or a supervisor of one (D-84).
     */
    private function isPreparerSide(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->preparers->isPreparer($user, $this->templateOf($monthlyReport));
    }

    private function templateOf(MonthlyReport $monthlyReport): ReportTemplate
    {
        return $monthlyReport->relationLoaded('template')
            ? $monthlyReport->template
            : ReportTemplate::query()->findOrFail($monthlyReport->report_template_id);
    }

    /**
     * Anyone who takes part in approving this report: its officer or the
     * MEAL Manager (seen marks, reopen decisions and the like).
     */
    private function isValidator(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->isOfficer($user, $monthlyReport) || $this->isManager($user, $monthlyReport);
    }

    /**
     * Whether the report is sent and still waits for its officer.
     */
    private function atOfficerStep(MonthlyReport $monthlyReport): bool
    {
        return $monthlyReport->status === MonthlyReportStatus::Submitted && $monthlyReport->officer_approved_at === null;
    }

    /**
     * Whether the person who acts on the officer step is this user: the
     * officer, or the MEAL Manager where he stands in as the officer.
     */
    private function actsAsOfficer(User $user, MonthlyReport $monthlyReport): bool
    {
        return $this->managerIsOfficer($monthlyReport)
            ? $this->isManager($user, $monthlyReport)
            : $this->isOfficer($user, $monthlyReport);
    }

    /**
     * Whether the MEAL Manager acts as the officer of this report's place: he
     * is its officer himself, the place (an old report) has no officer, or
     * the officer prepared or sent this report himself and so may not approve
     * it (MonthlyReport::officerStandsAside). Mirrored by the validatableBy
     * queue.
     */
    private function managerIsOfficer(MonthlyReport $monthlyReport): bool
    {
        $officer = MealCoverage::officerForPlace($this->templateOf($monthlyReport)->place());

        return $officer === null
            || $officer === MealCoverage::mealManagerEmployeeId()
            || MonthlyReport::officerStandsAside($monthlyReport, $officer);
    }

    /**
     * The place's MEAL officer (or Super Admin). Never the preparer, the
     * submitter or the General Manager.
     */
    private function isOfficer(User $user, MonthlyReport $monthlyReport): bool
    {
        if (! $this->mayApprove($user, $monthlyReport)) {
            return false;
        }

        if ($user->hasRole('Super Admin')) {
            return true;
        }

        return $user->employee_id !== null
            && $user->employee_id === MealCoverage::officerForPlace($this->templateOf($monthlyReport)->place());
    }

    /**
     * The MEAL Manager slot holder (or Super Admin); with no slot holder, any
     * MEAL role holder (D-12a). Never the preparer, the submitter or the
     * General Manager.
     */
    private function isManager(User $user, MonthlyReport $monthlyReport): bool
    {
        if (! $this->mayApprove($user, $monthlyReport)) {
            return false;
        }

        if ($user->hasRole('Super Admin')) {
            return true;
        }

        $manager = MealCoverage::mealManagerEmployeeId();

        return $manager === null
            ? $user->hasRole('MEAL')
            : $user->employee_id !== null && $user->employee_id === $manager;
    }

    /**
     * Who acts on an officer-approved report: the MEAL Manager, never the
     * user who gave the officer approval ("someone above him must sign it
     * off", Rami's answers 2026-12-04). With the slot vacant another MEAL
     * role holder does.
     */
    private function signsOffOfficerApproval(User $user, MonthlyReport $monthlyReport): bool
    {
        return $user->id !== $monthlyReport->officer_approved_by && $this->isManager($user, $monthlyReport);
    }

    private function mayApprove(User $user, MonthlyReport $monthlyReport): bool
    {
        return $user->can('reports.approve')
            && ! $user->hasRole('General Manager')
            && ! in_array($user->id, [$monthlyReport->prepared_by, $monthlyReport->submitted_by], true);
    }

    /**
     * The manager of the report's program.
     */
    private function isProgramManager(User $user, MonthlyReport $monthlyReport): bool
    {
        return $user->employee_id !== null
            && Program::query()->whereKey($this->templateOf($monthlyReport)->program_id)->where('manager_id', $user->employee_id)->exists();
    }
}
