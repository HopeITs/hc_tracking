<?php

namespace Database\Seeders;

use App\Actions\DonorReports\SaveDonorReportSnapshot;
use App\Actions\Donors\SaveDonor;
use App\Actions\FundingAgreements\SaveAgreementInstallments;
use App\Actions\FundingAgreements\SaveDonorReport;
use App\Actions\FundingAgreements\SaveFundingAgreement;
use App\Actions\Proposals\SaveProposalFile;
use App\Actions\Proposals\SetGrantDates;
use App\Actions\Results\CopyResultTree;
use App\Actions\Results\SaveActivity;
use App\Actions\Results\SaveResult;
use App\Actions\Risks\SaveFrameworkRisk;
use App\Actions\StrategicPlans\ReviewStrategicPlan;
use App\Actions\StrategicPlans\SaveStrategicPlan;
use App\Actions\StrategicPlans\SubmitStrategicPlan;
use App\Actions\Targets\SaveProposalTargetsGrid;
use App\Actions\Tasks\SaveDepartmentTask;
use App\Actions\Transfers\SaveTransfer;
use App\Enums\ArStatus;
use App\Enums\IndicatorMeasure;
use App\Enums\MediaCollection;
use App\Enums\ProposalPlanWindow;
use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Enums\ReviewerSlot;
use App\Enums\ReviewStage;
use App\Enums\TaskKind;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\HrDepartment;
use App\Models\Indicator;
use App\Models\Media;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalReviewer;
use App\Models\ProposalStatusNote;
use App\Models\Result;
use App\Models\Risk;
use App\Models\StrategicPlan;
use App\Models\Strategy;
use App\Models\Task;
use App\Models\User;
use App\Support\ProposalFramework;
use App\Support\Slots;
use App\Support\StrategicPlanIndicators;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fills every proposal page, every donor card and the current strategy so no
 * panel is left empty: each proposal gets, where it has none, a logical
 * framework (its program framework copied, or a small one of its own),
 * activities with counts, logframe risks, targets per location row,
 * Media / Finance / Logistics department tasks, documents (small real PDFs),
 * a status history and reviewers; each donor-approved one gets an
 * installment schedule, transfers paying it (received in full, in part,
 * on their way, late and upcoming), its actual grant dates (the planned
 * ones, through SetGrantDates) and donor reports, composed with their
 * snapshot for periods already over. A donor with no agreement gets a small
 * "Showcase grant — <donor>" (HC-SHOWCASE-D<id>). Every donor gets its contact
 * details and a next step, and every program of the current strategy gets a
 * strategic plan.
 *
 * It goes through the real actions as a Super Admin wherever one fits
 * (status history and reviewers are written as rows: no action writes a past
 * step), reuses existing HR-synced users, records no activity and sends no
 * notification. Anything an action refuses is skipped and listed at the end.
 * Not part of DatabaseSeeder. Run it by hand; it is safe to run again: every
 * block fills only what is missing.
 *
 * Run: php artisan db:seed --class=RecordProposalShowcaseSeeder
 */
class RecordProposalShowcaseSeeder extends Seeder
{
    /**
     * A minimal valid PDF, so a stored document opens.
     */
    private const Pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 595 842]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

    /**
     * Logframe risks offered to every proposal: [Arabic, English, likelihood, severity, mitigation].
     *
     * @var list<array{0: string, 1: string, 2: int, 3: int, 4: string}>
     */
    private const Risks = [
        ['انخفاض قيمة العملة المحلية وتآكل الميزانية', 'Local currency loses value and erodes the budget', 3, 3, 'Budget in EUR, convert in small tranches and review prices every quarter.'],
        ['انقطاع الكهرباء ونقص الوقود يعطلان الجلسات', 'Power and fuel shortages interrupt sessions', 3, 2, 'Solar backup at the centre and a fuel reserve for two weeks.'],
        ['انسحاب المستفيدين قبل إكمال النشاط', 'Beneficiaries drop out before completing the activity', 2, 2, 'Follow-up calls after two missed sessions and flexible timings.'],
    ];

    private User $actor;

    private CarbonImmutable $today;

    /** @var list<string> */
    private array $skipped = [];

    public function run(): void
    {
        $actor = User::query()->role(config('access-control.administrator_roles', []))->whereNotNull('employee_id')->orderBy('id')->first();

        if ($actor === null) {
            $this->command?->warn('No HR-synced administrator found: run hr:sync-users first.');

            return;
        }

        $this->actor = $actor;
        $this->today = CarbonImmutable::today();
        $notifications = Notification::getFacadeRoot();

        // The actions notify people directly; a showcase must stay quiet.
        Notification::fake();
        Auth::setUser($actor);

        try {
            Activity::withoutRecording(function (): void {
                $this->createDonorGrants();

                foreach (Proposal::query()->orderBy('id')->get() as $proposal) {
                    $this->fillProposal($proposal);
                }

                $this->fillDonors();
                $this->fillStrategicPlans();
            });
        } finally {
            Notification::swap($notifications);
            Auth::forgetUser();
        }

        foreach ($this->skipped as $line) {
            $this->command?->warn($line);
        }
    }

    /**
     * One small donor-approved grant for every donor that has no funding
     * agreement: the app holds one agreement per proposal, always with the
     * proposal's own donor, so a donor cannot be added to another grant.
     * Each is named "Showcase grant — <donor>" and numbered HC-SHOWCASE-D<id>;
     * about a third ended in 2025-2026 so final reports apply. The agreement
     * goes through the agreement form's action; the proposal loop then fills
     * the rest (dates, schedule, transfers, reports, framework, files).
     */
    private function createDonorGrants(): void
    {
        $donors = Donor::query()->whereDoesntHave('donorProposals')->orderBy('id')->get();

        foreach ($donors as $index => $donor) {
            $number = 'HC-SHOWCASE-D'.$donor->id;
            $ended = $index % 3 === 0;
            $begin = $ended ? CarbonImmutable::create(2025, 1 + $index % 6, 1) : CarbonImmutable::create(2026, 1 + $index % 9, 1);
            $currency = $index % 2 === 0 ? 'EUR' : 'USD';
            $budget = number_format(20000 + ($index % 7) * 7500, 2, '.', '');

            $proposal = Proposal::query()->where('internal_project_number', $number)->first()
                ?? Proposal::query()->create([
                    'name' => 'Showcase grant — '.$donor->name,
                    'donor_id' => $donor->id,
                    'internal_project_number' => $number,
                    'planned_date_begin' => $begin->toDateString(),
                    'planned_date_end' => $begin->addYear()->subDay()->toDateString(),
                    'status' => ProposalStatus::Approved,
                    'requested_budget' => $budget,
                    'requested_currency' => $currency,
                    'notes' => 'Showcase: a small grant created so this donor shows an agreement, installments and transfers.',
                ]);

            if ($proposal->donorProposals()->doesntExist()) {
                app(SaveFundingAgreement::class)->handle(null, [
                    'agreementProposalId' => $proposal->id,
                    'budget' => $budget,
                    'agreementCurrency' => $currency,
                    'externalProjectNumber' => 'SHOW-'.$donor->id,
                ]);
            }
        }
    }

    /**
     * The actual grant dates of a donor-approved grant that lacks them, set to
     * its planned dates so no calendar, plan or monthly report moves.
     */
    private function fillGrantDates(Proposal $proposal): void
    {
        if (! $proposal->status->isApprovedByDonor() || ! $proposal->lacksGrantDates()) {
            return;
        }

        $begin = $proposal->actual_date_begin ?? $proposal->planned_date_begin;
        $end = $proposal->effectiveDateEnd() ?? $proposal->planned_date_end;

        if ($begin === null || $end === null) {
            return;
        }

        app(SetGrantDates::class)->handle($proposal, ['begin' => $begin->toDateString(), 'end' => $end->toDateString()], $this->actor);
        $proposal->refresh();
    }

    /**
     * Composed donor reports (with their snapshot) for periods already over:
     * the grant's first quarter once it has passed, and the final narrative
     * and financial reports of a grant that has ended. Skipped for a
     * self-funded grant, which reports to no donor.
     */
    private function fillReportSnapshots(Proposal $proposal): void
    {
        $proposal->loadMissing('donor');
        $begin = $proposal->actual_date_begin;
        $end = $proposal->effectiveDateEnd();

        if (! $this->isRunning($proposal) || $begin === null || $end === null || $proposal->donor?->is_internal
            || DonorReport::query()->whereIn('donor_proposal_id', $proposal->donorProposals()->select('id'))->whereNotNull('snapshot')->exists()) {
            return;
        }

        $reports = [];
        $firstQuarterEnd = $begin->startOfMonth()->addMonthsNoOverflow(3)->subDay();

        if ($firstQuarterEnd->lt($this->today)) {
            $reports[] = ['quarterly', 'narrative', $begin->format('Y-m'), null, 'First quarter narrative report', $firstQuarterEnd->addMonth()];
        }

        if ($end->lt($this->today)) {
            $reports[] = ['custom', 'narrative', $begin->format('Y-m'), $end->format('Y-m'), 'Final narrative report', $end->addMonths(2)];
            $reports[] = ['custom', 'financial', $begin->format('Y-m'), $end->format('Y-m'), 'Final financial report', $end->addMonths(2)];
        }

        foreach ($reports as [$period, $type, $startMonth, $endMonth, $title, $due]) {
            app(SaveDonorReportSnapshot::class)->handle($proposal, [
                'period_type' => $period,
                'start_month' => $startMonth,
                'end_month' => $endMonth,
                'type' => $type,
                'audience' => 'donor',
                'due_on' => $due->toDateString(),
                'title' => $title,
                'notes' => 'Composed for the showcase from the grant\'s figures.',
            ], $this->actor);
        }
    }

    private function fillProposal(Proposal $proposal): void
    {
        foreach ([
            'grant dates' => fn () => $this->fillGrantDates($proposal),
            'framework' => fn () => $this->fillFramework($proposal),
            'activities' => fn () => $this->fillActivities($proposal),
            'risks' => fn () => $this->fillRisks($proposal),
            'targets' => fn () => $this->fillTargets($proposal),
            'installments' => fn () => $this->fillInstallments($proposal),
            'transfers' => fn () => $this->fillTransfers($proposal),
            'donor reports' => fn () => $this->fillDonorReports($proposal),
            'report snapshots' => fn () => $this->fillReportSnapshots($proposal),
            'department tasks' => fn () => $this->fillDepartmentTasks($proposal),
            'documents' => fn () => $this->fillDocuments($proposal),
            'status history' => fn () => $this->fillStatusHistory($proposal),
            'reviewers' => fn () => $this->fillReviewers($proposal),
        ] as $part => $fill) {
            try {
                $fill();
            } catch (ValidationException $exception) {
                $this->skipped[] = "{$proposal->slug}: {$part} refused: ".collect($exception->errors())->flatten()->first();
            } catch (AuthorizationException $exception) {
                $this->skipped[] = "{$proposal->slug}: {$part} not allowed: ".$exception->getMessage();
            }
        }
    }

    /**
     * The program framework copied (results and indicators with their
     * targets); a proposal with no program gets an outcome and two outputs.
     */
    private function fillFramework(Proposal $proposal): void
    {
        if ($proposal->results()->exists() || $proposal->isPayroll()) {
            return;
        }

        $programIds = ProposalFramework::programIds($proposal);

        if ($programIds !== []) {
            $resultIds = Result::query()->programFramework()->whereIn('program_id', $programIds)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $indicatorIds = Indicator::query()->whereIn('result_id', $resultIds)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($resultIds !== []) {
                app(CopyResultTree::class)->copySelection($proposal, $resultIds, $indicatorIds, true);

                return;
            }
        }

        $outcome = $this->saveResult($proposal, "People reached by {$proposal->name} are better able to meet their needs.", ResultType::Outcome, null);
        $this->saveResult($proposal, 'Services delivered to the families selected for the project.', ResultType::Output, $outcome->id);
        $this->saveResult($proposal, 'Staff and volunteers trained to deliver and follow up the services.', ResultType::Output, $outcome->id);
    }

    /**
     * Two activities under the first outputs, each with what it counts.
     */
    private function fillActivities(Proposal $proposal): void
    {
        if ($proposal->isPayroll() || $proposal->results()->where('type', ResultType::Activity->value)->exists()) {
            return;
        }

        $outputs = $proposal->results()->where('type', ResultType::Output->value)->orderBy('id')->limit(2)->get();

        foreach ($outputs as $index => $output) {
            [$statement, $count, $target] = $index === 0
                ? ['Run the weekly sessions with the selected families.', 'Sessions held', '48']
                : ['Train the team and hold monthly follow-up visits.', 'Follow-up visits made', '24'];

            $activity = $this->saveResult($proposal, $statement, ResultType::Activity, $output->id);
            app(SaveActivity::class)->saveCount($proposal, $activity, null, $count, $target);
        }
    }

    private function saveResult(Proposal $proposal, string $statement, ResultType $type, ?int $parentId): Result
    {
        return app(SaveResult::class)->handle(null, [
            'statement' => $statement,
            'type' => $type->value,
            'checkout_period' => 'monthly',
            'program_id' => null,
            'parent_id' => $parentId,
            'contributes_to_result_id' => null,
        ], $proposal);
    }

    private function fillRisks(Proposal $proposal): void
    {
        if ($proposal->isPayroll() || Risk::query()->where('proposal_id', $proposal->id)->exists()) {
            return;
        }

        foreach (self::Risks as [$arabic, $english, $likelihood, $severity, $solution]) {
            app(SaveFrameworkRisk::class)->handle($proposal, null, [
                'name' => $arabic,
                'name_en' => $english,
                'likelihood' => $likelihood,
                'severity' => $severity,
                'solution' => $solution,
            ]);
        }
    }

    /**
     * One target per library-linked indicator per location row.
     */
    private function fillTargets(Proposal $proposal): void
    {
        if (PlanIndicator::query()->where('source_type', SaveProposalTargetsGrid::SourceType)->where('source_id', $proposal->id)->exists()
            || in_array($proposal->status, [ProposalStatus::Rejected, ProposalStatus::Completed], true)) {
            return;
        }

        $rows = ProposalLocation::query()->where('proposal_id', $proposal->id)->whereNotNull('program_id')->orderBy('id')->get();
        $indicators = Indicator::query()
            ->whereIn('result_id', $proposal->results()->select('id'))
            ->whereNotNull('library_indicator_id')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty() || $indicators->isEmpty()) {
            return;
        }

        $cells = [];

        foreach ($rows as $row) {
            foreach ($indicators as $index => $indicator) {
                $cells[] = [
                    'indicator_id' => $indicator->id,
                    'location_id' => $row->id,
                    'value' => $indicator->measure === IndicatorMeasure::Percentage ? '75' : (string) (120 + $index * 60),
                    'period' => 'quarterly',
                    'version' => null,
                ];
            }
        }

        app(SaveProposalTargetsGrid::class)->handle($proposal, $cells);
    }

    /**
     * Transfers paying the installments of each agreement of a donor-approved
     * proposal that has none recorded yet, through the transfer form's action:
     * the first installment due is received in full (less a 1% bank fee), the
     * second is received in part (or, on every fourth agreement, sent and
     * still on its way), any later one already due was never sent (late), and
     * every installment still to come has its transfer planned (upcoming).
     */
    private function fillTransfers(Proposal $proposal): void
    {
        if (! $this->isRunning($proposal)) {
            return;
        }

        foreach (DonorProposal::query()->where('proposal_id', $proposal->id)->orderBy('id')->get() as $agreement) {
            if ($agreement->transfers()->exists()) {
                continue;
            }

            $currency = $agreement->getRawOriginal('currency');
            $accountId = Account::query()->active()->where('currency', $currency)->orderBy('id')->value('id');
            $due = 0;

            foreach ($agreement->installments()->orderBy('sequence')->get() as $installment) {
                $scheduled = CarbonImmutable::parse($installment->scheduled_date);
                $amount = (float) $installment->amount;

                if ($scheduled->gt($this->today)) {
                    $this->saveTransfer($agreement, $installment->id, $currency, null, $amount, $scheduled, 'upcoming');

                    continue;
                }

                $state = match ($due++) {
                    0 => 'received',
                    1 => $agreement->id % 4 === 1 ? 'transit' : 'partly',
                    default => 'late',
                };

                $this->saveTransfer($agreement, $installment->id, $currency, $accountId, $state === 'partly' ? round($amount / 2, 2) : $amount, $scheduled, $state);
            }
        }
    }

    /**
     * @param  'received'|'partly'|'transit'|'late'|'upcoming'  $state
     */
    private function saveTransfer(DonorProposal $agreement, int $installmentId, string $currency, mixed $accountId, float $amount, CarbonImmutable $scheduled, string $state): void
    {
        $isReceived = in_array($state, ['received', 'partly'], true);
        $isSent = $isReceived || $state === 'transit';
        $sentOn = min($scheduled->addDays(2), $this->today);
        $receivedOn = min($scheduled->addDays(6), $this->today);
        $fees = $isReceived ? round($amount * 0.01, 2) : 0.0;

        app(SaveTransfer::class)->handle(null, [
            'transferAgreementId' => $agreement->id,
            'transferAccountId' => $isSent && $accountId !== null ? (int) $accountId : null,
            'transferInstallmentId' => $installmentId,
            'paymentAmount' => number_format($amount, 2, '.', ''),
            'transferredCurrency' => $currency,
            'scheduledDate' => $scheduled->toDateString(),
            'transferDate' => $isSent ? $sentOn->toDateString() : '',
            'arrivalDate' => $isReceived ? $receivedOn->toDateString() : '',
            'fees' => number_format($fees, 2, '.', ''),
            'feesCurrency' => $currency,
            'amountReceived' => $isReceived ? number_format($amount, 2, '.', '') : '',
            'exchangeRate' => '1',
            'netAmountReceived' => $isReceived ? number_format($amount - $fees, 2, '.', '') : '',
            'receivedCurrency' => $currency,
            'receiveDate' => $isReceived ? $receivedOn->toDateString() : '',
            'transferArStatus' => $isReceived ? ArStatus::Received->value : ArStatus::Pending->value,
        ]);
    }

    /**
     * Three installments (40 / 35 / 25 %) across the grant on each agreement
     * of a donor-approved proposal that has no schedule yet.
     */
    private function fillInstallments(Proposal $proposal): void
    {
        if (! $this->isRunning($proposal)) {
            return;
        }

        $begin = $proposal->actual_date_begin ?? $proposal->planned_date_begin ?? $this->today;
        $end = $proposal->planned_date_end ?? $begin->addYear();
        $months = max(3, (int) $begin->diffInMonths($end));

        foreach (DonorProposal::query()->where('proposal_id', $proposal->id)->get() as $agreement) {
            if ($agreement->installments()->exists() || (float) $agreement->budget <= 0) {
                continue;
            }

            $cents = (int) round((float) $agreement->budget * 100);
            $first = intdiv($cents * 40, 100);
            $second = intdiv($cents * 35, 100);
            $currency = $agreement->getRawOriginal('currency');

            app(SaveAgreementInstallments::class)->handle($agreement, [
                ['sequence' => 1, 'amount' => number_format($first / 100, 2, '.', ''), 'currency' => $currency, 'scheduled_date' => $begin->toDateString()],
                ['sequence' => 2, 'amount' => number_format($second / 100, 2, '.', ''), 'currency' => $currency, 'scheduled_date' => $begin->addMonths(intdiv($months, 3))->toDateString()],
                ['sequence' => 3, 'amount' => number_format(($cents - $first - $second) / 100, 2, '.', ''), 'currency' => $currency, 'scheduled_date' => $begin->addMonths(intdiv($months * 2, 3))->toDateString()],
            ]);
        }
    }

    /**
     * An interim narrative, a final narrative and a final financial report on
     * each agreement of a donor-approved proposal that has none.
     */
    private function fillDonorReports(Proposal $proposal): void
    {
        if (! $this->isRunning($proposal)) {
            return;
        }

        $begin = $proposal->actual_date_begin ?? $proposal->planned_date_begin ?? $this->today;
        $end = $proposal->planned_date_end ?? $begin->addYear();
        $middle = $begin->addDays(intdiv((int) $begin->diffInDays($end), 2));

        // An ended grant with its dates gets its final reports composed instead (fillReportSnapshots).
        $finalsComposed = $proposal->actual_date_begin !== null && ($proposal->effectiveDateEnd()?->lt($this->today) ?? false);

        foreach (DonorProposal::query()->where('proposal_id', $proposal->id)->get() as $agreement) {
            if ($agreement->reports()->exists()) {
                continue;
            }

            $planned = [['Interim narrative report', 'narrative', $middle->addMonth()]];

            if (! $finalsComposed) {
                $planned[] = ['Final narrative report', 'narrative', $end->addMonths(2)];
                $planned[] = ['Final financial report', 'financial', $end->addMonths(2)];
            }

            foreach ($planned as [$title, $type, $due]) {
                app(SaveDonorReport::class)->handle($agreement->id, null, [
                    'reportTitle' => $title,
                    'reportType' => $type,
                    'reportDueOn' => $due->toDateString(),
                ]);
            }
        }
    }

    /**
     * A Media photo request, a Finance task and a Logistics task, while the
     * proposal's plan is open.
     */
    private function fillDepartmentTasks(Proposal $proposal): void
    {
        $window = ProposalPlanWindow::for($proposal->status);

        if (! in_array($window, [ProposalPlanWindow::Planning, ProposalPlanWindow::Execution], true)
            || Task::query()->withoutGlobalScopes()->where('source_type', 'proposal')->where('source_id', $proposal->id)->whereNotNull('department_id')->exists()) {
            return;
        }

        $departments = HrDepartment::query()->whereIn('code', ['Comm', 'Fin', 'Logi'])->pluck('id', 'code');

        foreach ([
            ['Comm', TaskKind::MediaDeliverable, 'Photos of the activities for the donor report', ['photos'], 25],
            ['Fin', TaskKind::Financial, 'Prepare the budget follow-up for the quarter', null, 30],
            ['Logi', TaskKind::General, 'Buy the supplies listed in the procurement plan', null, 45],
        ] as [$code, $kind, $title, $mediaKinds, $dueIn]) {
            if (! isset($departments[$code])) {
                continue;
            }

            app(SaveDepartmentTask::class)->handle($proposal, null, [
                'title' => $title,
                'description' => 'Requested for the showcase so the plan has work in every department.',
                'department_id' => (int) $departments[$code],
                'kind' => $kind->value,
                'media_kinds' => $mediaKinds,
                'requested_on' => $this->today->subDays(10)->toDateString(),
                'start_date' => $this->today->subDays(5)->toDateString(),
                'due_date' => $this->today->addDays($dueIn)->toDateString(),
            ]);
        }
    }

    /**
     * The documents a proposal at its stage would have, as small PDFs.
     */
    private function fillDocuments(Proposal $proposal): void
    {
        if (Media::query()->where('mediable_type', 'proposal')->where('mediable_id', $proposal->id)->exists()) {
            return;
        }

        $files = [['Concept note', MediaCollection::ConceptNote]];

        if (! in_array($proposal->status, [ProposalStatus::ConceptNote, ProposalStatus::ConceptNoteReview, ProposalStatus::ConceptNoteSubmitted], true)) {
            $files[] = ['Full proposal and budget', MediaCollection::Proposal];
        }

        if ($proposal->status->isApprovedByDonor()) {
            $files[] = ['Signed grant agreement', MediaCollection::Agreement];
        }

        foreach ($files as [$name, $collection]) {
            app(SaveProposalFile::class)->handle($proposal, null, UploadedFile::fake()->createWithContent($name.'.pdf', self::Pdf), [
                'fileCategory' => $collection->value,
                'fileDisplayName' => $name,
            ]);
        }
    }

    /**
     * The steps that led to the current status, as plain history rows.
     */
    private function fillStatusHistory(Proposal $proposal): void
    {
        if (ProposalStatusNote::query()->where('proposal_id', $proposal->id)->exists()) {
            return;
        }

        $path = [
            [ProposalStatus::ConceptNote, 'Concept note drafted with the program team.'],
            [ProposalStatus::ConceptNoteReview, 'Sent to the program and MEAL managers for review.'],
            [ProposalStatus::ConceptNoteSubmitted, 'Concept note sent to the donor.'],
            [ProposalStatus::ProposalDraft, 'The donor asked for a full proposal; drafting started.'],
            [ProposalStatus::ProposalReview, 'Budget and logframe reviewed internally.'],
            [ProposalStatus::Submitted, 'Full proposal submitted to the donor.'],
        ];
        $final = match ($proposal->status) {
            ProposalStatus::Approved, ProposalStatus::Active => [ProposalStatus::Approved, 'The donor approved the proposal; agreement signed.'],
            ProposalStatus::Rejected => [ProposalStatus::Rejected, 'The donor declined the proposal this round.'],
            default => null,
        };
        $steps = [];

        foreach ($path as $step) {
            $steps[] = $step;

            if ($step[0] === $proposal->status) {
                break;
            }
        }

        if ($final !== null) {
            $steps[] = $final;
        }

        $start = ($proposal->planned_date_begin ?? $this->today)->subMonths(count($steps) + 1);

        foreach ($steps as $index => [$status, $context]) {
            ProposalStatusNote::query()->create([
                'proposal_id' => $proposal->id,
                'status' => $status,
                'context' => $context,
                'date' => min($start->addMonths($index), $this->today)->toDateString(),
                'changed_by' => $this->actor->id,
            ]);
        }
    }

    /**
     * The MEAL and Finance managers as reviewers (and the CEO on a proposal
     * past the concept note), as plain rows.
     */
    private function fillReviewers(Proposal $proposal): void
    {
        if (ProposalReviewer::query()->where('proposal_id', $proposal->id)->exists()) {
            return;
        }

        $seen = $proposal->status->isApprovedByDonor() || $proposal->status === ProposalStatus::Rejected;
        $seats = [
            [ReviewStage::ConceptNote, ReviewerSlot::MealManager],
            [ReviewStage::Proposal, ReviewerSlot::FinanceManager],
            [ReviewStage::Proposal, ReviewerSlot::Ceo],
        ];

        foreach ($seats as [$stage, $slot]) {
            $employeeId = $this->holder($slot->value);

            if ($employeeId === null) {
                continue;
            }

            ProposalReviewer::query()->firstOrCreate(
                ['proposal_id' => $proposal->id, 'stage' => $stage, 'employee_id' => $employeeId],
                [
                    'slot' => $slot,
                    'seen_at' => $seen ? $this->today->subMonths(6) : null,
                    'note' => $seen ? 'Budget and logframe look right; go ahead.' : null,
                    'added_by' => $this->actor->id,
                ],
            );
        }
    }

    /**
     * Contact person, email, phone, country, last contact and a next step on
     * every donor that misses one, through the donor form's action.
     */
    private function fillDonors(): void
    {
        $countries = ['Germany', 'Austria', 'Italy', 'Switzerland', 'Netherlands', 'United Kingdom'];
        $people = ['Anna Weber', 'Marco Rossi', 'Claire Martin', 'Johannes Bauer', 'Sophie de Vries', 'Thomas Keller'];
        $steps = ['Send the interim report and photos', 'Share the renewal concept note', 'Invite to the field visit', 'Confirm the next funding round'];

        foreach (Donor::query()->orderBy('id')->get() as $index => $donor) {
            if (filled($donor->contact_person) && filled($donor->email) && filled($donor->phone) && filled($donor->country)
                && $donor->last_contacted_on !== null && filled($donor->next_step)) {
                continue;
            }

            $handle = str((string) $donor->name)->slug('.')->limit(24, '')->toString();

            app(SaveDonor::class)->handle($donor, [
                'name' => $donor->name,
                'donorType' => $donor->getRawOriginal('type'),
                'contactPerson' => filled($donor->contact_person) ? $donor->contact_person : $people[$index % count($people)],
                'email' => filled($donor->email) ? $donor->email : "partnerships@{$handle}.example.org",
                'phone' => filled($donor->phone) ? $donor->phone : '+49 30 '.str_pad((string) (5550100 + $index), 7, '0', STR_PAD_LEFT),
                'country' => filled($donor->country) ? $donor->country : $countries[$index % count($countries)],
                'notes' => $donor->notes,
                'lastContactedOn' => $donor->last_contacted_on?->toDateString() ?? $this->today->subDays(10 + $index % 50)->toDateString(),
                'nextStep' => filled($donor->next_step) ? $donor->next_step : $steps[$index % count($steps)],
                'nextStepDueOn' => $donor->next_step_due_on?->toDateString() ?? $this->today->addDays(7 + $index % 30)->toDateString(),
            ], $this->actor);
        }
    }

    /**
     * A strategic plan for every program of the current strategy that has
     * none: most approved, some waiting for the program manager, one draft.
     */
    private function fillStrategicPlans(): void
    {
        $year = $this->today->year;
        $strategy = Strategy::query()->where('start_year', '<=', $year)->where('end_year', '>=', $year)->orderBy('id')->first();

        if ($strategy === null) {
            return;
        }

        $states = ['approved', 'approved', 'submitted', 'approved', 'submitted', 'draft'];
        $missing = Program::query()->where('strategy_id', $strategy->id)->orderBy('id')->get()
            ->reject(fn (Program $program): bool => StrategicPlan::query()->where('strategy_id', $strategy->id)->where('program_id', $program->id)->exists())
            ->values();

        foreach ($missing as $index => $program) {
            $indicators = StrategicPlanIndicators::for($program->id)->take(3);

            if ($indicators->isEmpty()) {
                $this->skipped[] = "Strategic plan of {$program->name}: its program framework has no indicator to link.";

                continue;
            }

            $years = range($strategy->start_year, $strategy->end_year);
            $goals = [];
            $targets = [];

            foreach ($years as $k => $planYear) {
                $goals[$planYear] = match (true) {
                    $k === 0 => "Run {$program->name} in every planned city and reach the first full cohort.",
                    $k === count($years) - 1 => "Hand {$program->name} over to local partners with the results documented.",
                    default => "Grow {$program->name} by a quarter and keep most participants to the end.",
                };

                foreach ($indicators as $n => $indicator) {
                    $targets[$indicator->id][$planYear] = $indicator->measure === IndicatorMeasure::Percentage
                        ? (string) min(100, 60 + $k * 7)
                        : (string) ((100 + $n * 50) * ($k + 1));
                }
            }

            $plan = app(SaveStrategicPlan::class)->handle($this->actor, $strategy, $program, [
                'goals' => $goals,
                'indicators' => array_values($indicators->pluck('id')->all()),
                'targets' => $targets,
            ]);
            $state = $states[$index % count($states)];

            if ($state === 'draft') {
                continue;
            }

            $plan = app(SubmitStrategicPlan::class)->handle($this->actor, $plan);

            if ($state === 'approved') {
                app(ReviewStrategicPlan::class)->approve($this->actor, $plan);
            }
        }
    }

    private function isRunning(Proposal $proposal): bool
    {
        return in_array($proposal->status, [ProposalStatus::Approved, ProposalStatus::Active], true);
    }

    private function holder(string $slot): ?int
    {
        try {
            return Slots::holderOf($slot);
        } catch (Throwable) {
            return null;
        }
    }
}
