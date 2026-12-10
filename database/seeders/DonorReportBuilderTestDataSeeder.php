<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Locations\ActivateLocation;
use App\Actions\Locations\ArchiveLocation;
use App\Actions\MonthlyReports\ApproveMonthlyReportAsOfficer;
use App\Actions\MonthlyReports\OpenMonthlyReport;
use App\Actions\MonthlyReports\SaveMonthlyReportActivities;
use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Actions\MonthlyReports\SaveMonthlyReportBeneficiaries;
use App\Actions\MonthlyReports\SaveMonthlyReportFieldValues;
use App\Actions\MonthlyReports\SaveMonthlyReportFile;
use App\Actions\MonthlyReports\SaveMonthlyReportLines;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\MonthlyReports\ValidateMonthlyReport;
use App\Enums\ActivityKind;
use App\Enums\ActivityStatus;
use App\Enums\AssignmentStatus;
use App\Enums\DonorAttribution;
use App\Enums\ExtraFieldType;
use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportEntryKind;
use App\Enums\MonthlyReportStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Enums\QuestionResponder;
use App\Enums\ReportTemplateStatus;
use App\Events\ProposalStatusChanged;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalStatusNote;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\User;
use App\Support\MealCoverage;
use App\Support\MonthlyReportActivities;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportSupportingFiles;
use App\Support\Reporting\BeneficiaryLayout;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Test data for the special donor report builder on the online test site
 * (user request 2026-12-10). Fills and fully approves monthly reports of two
 * proposals so the builder has something to show:
 *
 * - Micro Projects - Latakia - ACN: December 2026 and January 2027. The
 *   proposal-wide targets its template reports are attached to its one
 *   center first, so their figures reach the builder's indicator part.
 * - Micro Projects - Aleppo - CP: October, November and December 2026. Its
 *   grant start is set to 1 October 2026 and it moves Approved → Active
 *   through ActivateLocation.
 *
 * Every report runs the real road (open, fill, send, MEAL officer approval,
 * MEAL Manager approval) acting as the template's main filler, the place's
 * MEAL officer and the MEAL Manager, with the clock set a few days after the
 * month ends so the app's own "too early" rules pass. Figures are fixed and
 * easy to add up: a count line holds 10 × the month's position (10, 20, 30).
 *
 * Writes nothing unless confirmed, records no activity and sends no
 * notification, and rolls every database write back if one step fails.
 * Run: `php artisan db:seed --class=DonorReportBuilderTestDataSeeder --force`.
 */
class DonorReportBuilderTestDataSeeder extends Seeder
{
    /**
     * proposal slug => the months ("Y-m") to fill in order, and the grant
     * start to set before activating it (null: leave the proposal as it is).
     *
     * @var array<string, array{months: list<string>, grant_start: string|null}>
     */
    public array $plan = [
        'micro-projects-latakia' => ['months' => ['2026-12', '2027-01'], 'grant_start' => null],
        'micro-projects-aleppo-cp' => ['months' => ['2026-10', '2026-11', '2026-12'], 'grant_start' => '2026-10-01'],
    ];

    private bool $grantsEverything = false;

    /** The clock as the seeder found it, put back between proposals and at the end. */
    private ?CarbonInterface $startClock = null;

    public function run(): void
    {
        $proposals = $this->proposals();

        foreach ($proposals as $slug => $proposal) {
            $this->command->info("{$proposal->name} ({$proposal->status->value}): ".implode(', ', $this->plan[$slug]['months']));
        }

        if (! $this->command->confirm('Fill and approve these monthly reports?', false)) {
            $this->command->warn('Nothing written.');

            return;
        }

        $this->startClock = CarbonImmutable::hasTestNow() ? CarbonImmutable::now() : null;
        Gate::before(fn (): ?bool => $this->grantsEverything ? true : null);
        $this->grantsEverything = true;

        try {
            Activity::withoutRecording(fn () => DB::transaction(function () use ($proposals): void {
                foreach ($proposals as $slug => $proposal) {
                    $this->seedProposal($proposal, $this->plan[$slug]);
                }
            }));
        } finally {
            $this->grantsEverything = false;
            $this->setClock($this->startClock);
            Auth::logout();
        }
    }

    /**
     * @return array<string, Proposal>
     */
    private function proposals(): array
    {
        $proposals = [];

        foreach (array_keys($this->plan) as $slug) {
            $proposals[$slug] = Proposal::query()->where('slug', $slug)->first()
                ?? throw new RuntimeException("No proposal with the slug [{$slug}].");
        }

        return $proposals;
    }

    /**
     * @param  array{months: list<string>, grant_start: string|null}  $plan
     */
    private function seedProposal(Proposal $proposal, array $plan): void
    {
        $this->setClock($this->startClock);
        $this->command->info($proposal->name);
        $template = $this->template($proposal);
        $row = $this->templateRow($proposal, $template);

        if ($plan['grant_start'] !== null) {
            $this->archiveWaitingCenters($proposal, $row);
            $this->activate($proposal->refresh(), $row->refresh(), CarbonImmutable::parse($plan['grant_start']));
        }

        $attached = $this->attachTargetsToCenter($proposal, $template, $row->refresh());

        if ($attached > 0) {
            $this->command->line("  {$attached} proposal-wide target(s) attached to the center.");
        }

        $people = $this->people($template);

        foreach ($plan['months'] as $position => $month) {
            $report = $this->seedMonth($template, CarbonImmutable::parse($month.'-01'), $position + 1, $people);
            $this->command->line("  {$month}: {$report->status->value}, {$report->lines()->count()} indicator line(s).");
        }
    }

    /**
     * The proposal's center row the template reports for (same place).
     */
    private function templateRow(Proposal $proposal, ReportTemplate $template): ProposalLocation
    {
        $place = $template->place();

        return $proposal->locations()->where('status', '!=', ProjectStatus::Archived->value)->with('centers')->get()
            ->first(fn (ProposalLocation $row): bool => $row->place()->equals($place))
            ?? throw new RuntimeException("{$proposal->name} has no center row for its report template's place.");
    }

    /**
     * The proposal's other centers that still wait (not active, no report
     * template) do not belong to it (user, 2026-12-10: the Latakia center
     * is separate from the Aleppo one): they are archived, never deleted,
     * so the proposal can become Active.
     */
    private function archiveWaitingCenters(Proposal $proposal, ProposalLocation $keep): void
    {
        $waiting = $proposal->locations()
            ->whereKeyNot($keep->id)
            ->whereNotIn('status', [ProjectStatus::Archived->value, ProjectStatus::Active->value])
            ->get();

        foreach ($waiting as $row) {
            $this->actAs($this->finalApprover());
            app(ArchiveLocation::class)->handle($row);
            $this->command->line("  Archived the waiting center row {$row->id} ({$row->label()}).");
        }
    }

    /**
     * Grant start set, then Approved → Active as confirming the template
     * would have done: the row's missing dates filled, the center owner's
     * acknowledgement recorded, then ActivateLocation.
     */
    private function activate(Proposal $proposal, ProposalLocation $row, CarbonImmutable $grantStart): void
    {
        $grantEnd = $proposal->actual_date_end ?? $proposal->planned_date_end;

        $proposal->forceFill(['actual_date_begin' => $grantStart, 'actual_date_end' => $grantEnd])->save();

        if ($proposal->status === ProposalStatus::Active) {
            return;
        }

        if ($proposal->status !== ProposalStatus::Approved) {
            throw new RuntimeException("{$proposal->name} is {$proposal->status->value}; only an Approved proposal can be activated.");
        }

        $row->forceFill([
            'start_date' => $row->start_date ?? $grantStart,
            'end_date' => $row->end_date ?? $grantEnd,
        ])->save();

        if ($row->status === ProjectStatus::Active) {
            $this->activateProposal($proposal);
            $this->command->line("  Activated, grant start {$grantStart->toDateString()}.");

            return;
        }

        $this->acknowledgeOwner($row);
        $row->refresh();

        if ($row->status !== ProjectStatus::Approved) {
            throw new RuntimeException("{$proposal->name}: its center row is {$row->status->value}, not approved.");
        }

        $this->actAs($this->finalApprover());
        app(ActivateLocation::class)->handle($row, 'template_confirmation');

        $this->command->line("  Activated, grant start {$grantStart->toDateString()}.");
    }

    /**
     * Approved → Active for a proposal whose center is already active (its
     * activation waited on a center now archived): what
     * ActivateLocation::activateProposal() does once no center waits.
     */
    private function activateProposal(Proposal $proposal): void
    {
        $this->actAs($this->finalApprover());

        $proposal->status = ProposalStatus::Active;
        $proposal->save();

        ProposalStatusNote::query()->create([
            'proposal_id' => $proposal->id,
            'status' => ProposalStatus::Active,
            'context' => __('proposals.activated_with_report_template'),
            'date' => today()->toDateString(),
            'changed_by' => Auth::id(),
            'is_correction' => false,
        ]);

        ProposalStatusChanged::dispatch($proposal->id, ProposalStatus::Approved, ProposalStatus::Active, Auth::user()?->id);
    }

    /**
     * The center owner accepts the row: a pending request is acknowledged
     * as the owner; with none (or a refused one) the owner takes it as if
     * they had put themselves there (HasAssignments::syncAssignment()).
     */
    private function acknowledgeOwner(ProposalLocation $row): void
    {
        $field = 'responsible_employee_id';

        if ($row->getAttribute($field) === null || $row->isAssignmentAcknowledged($field)) {
            return;
        }

        $owner = $this->userOf((int) $row->getAttribute($field), 'the center owner');
        $this->actAs($owner);
        $assignment = $row->currentAssignment($field);

        if ($assignment?->status === AssignmentStatus::Pending) {
            $assignment->acknowledge($owner);

            return;
        }

        $row->assignments()->current()->where('field', $field)->get()->each->supersede();
        $row->assignments()->create([
            'field' => $field,
            'employee_id' => $owner->employee_id,
            'assigned_by' => $owner->id,
            'status' => AssignmentStatus::Acknowledged,
            'responded_at' => now(),
            'responded_by' => $owner->id,
        ]);
        $row->assignmentAcknowledged($field);
    }

    private function template(Proposal $proposal): ReportTemplate
    {
        $templates = ReportTemplate::query()
            ->whereHas('proposals', fn ($query) => $query->whereKey($proposal->id))
            ->where('status', ReportTemplateStatus::Confirmed)
            ->with('program')
            ->get();

        if ($templates->count() !== 1) {
            throw new RuntimeException("{$proposal->name} has {$templates->count()} confirmed report templates; this seeder expects exactly one.");
        }

        return $templates->first();
    }

    /**
     * The builder counts only center targets, so the proposal-wide targets
     * the template reports move to the center row: the same target, so the
     * template lines keep pointing at it. Only for a proposal with one
     * center left, where proposal-wide and center targets mean the same.
     */
    private function attachTargetsToCenter(Proposal $proposal, ReportTemplate $template, ProposalLocation $row): int
    {
        if ($proposal->locations()->where('status', '!=', ProjectStatus::Archived->value)->count() !== 1) {
            return 0;
        }

        $targetIds = ReportTemplateLine::query()->where('report_template_id', $template->id)->pluck('plan_indicator_id')->all();

        return PlanIndicator::query()
            ->whereKey($targetIds)
            ->where('source_type', 'proposal')
            ->where('source_id', $row->proposal_id)
            ->whereNull('proposal_location_id')
            ->update(['proposal_location_id' => $row->id, ...PlanIndicator::placeColumnsForRow($row)]);
    }

    /**
     * @return array{filler: User, officer: User, manager: User}
     */
    private function people(ReportTemplate $template): array
    {
        return [
            'filler' => $template->mainFiller() ?? throw new RuntimeException("Template {$template->id} has no main filler."),
            'officer' => $this->userOf(MealCoverage::officerForPlace($template->place()), "the MEAL officer of template {$template->id}"),
            'manager' => $this->finalApprover(),
        ];
    }

    /**
     * Who gives the final approval: the MEAL Manager slot holder; with the
     * slot empty (or its holder not a tracking user), whoever gave the last
     * final approval of any monthly report, as the online site does today.
     */
    private function finalApprover(): User
    {
        $holder = MealCoverage::mealManagerEmployeeId();
        $lastApprover = User::query()
            ->whereKey(MonthlyReport::query()
                ->where('status', MonthlyReportStatus::Validated)
                ->whereNotNull('validated_by')
                ->latest('validated_at')
                ->limit(1)
                ->select('validated_by'))
            ->first();

        return ($holder === null ? null : User::query()->where('employee_id', $holder)->first())
            ?? $lastApprover
            ?? throw new RuntimeException('No tracking user for the MEAL Manager, and no monthly report was ever given final approval.');
    }

    /**
     * One month, from wherever it stands to Validated: a draft is opened,
     * filled and sent; the MEAL officer fills his part and approves; the
     * MEAL Manager gives the final approval. A validated month is left alone.
     *
     * @param  array{filler: User, officer: User, manager: User}  $people
     */
    private function seedMonth(ReportTemplate $template, CarbonImmutable $month, int $position, array $people): MonthlyReport
    {
        $existing = $template->monthlyReports()->whereDate('period', $month->toDateString())->first();

        if ($existing?->status === MonthlyReportStatus::Validated) {
            return $existing;
        }

        $sentOn = $month->addMonth()->setDay(3)->setTime(10, 0);

        if ($existing === null || $existing->status === MonthlyReportStatus::Draft) {
            $this->setClock($sentOn);
            $this->actAs($people['filler']);

            $report = app(OpenMonthlyReport::class)->handle($template, $month);
            $this->fillCenterPart($report, $position, $people['filler']);
            app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);
        }

        $report = $template->monthlyReports()->whereDate('period', $month->toDateString())->firstOrFail();

        if ($report->officer_approved_at === null) {
            $this->setClock($sentOn->addDay());
            $this->actAs($people['officer']);
            $this->fillMealPart($report, $position);

            if (! $people['officer']->is($people['manager'])) {
                app(ApproveMonthlyReportAsOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);
            }
        }

        $this->setClock($sentOn->addDays(2));
        $this->actAs($people['manager']);
        app(ValidateMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);

        return $report->fresh();
    }

    private function fillCenterPart(MonthlyReport $report, int $position, User $filler): void
    {
        $this->saveLines($report, MonthlyReportStatus::Draft, fn (MonthlyReportLine $line): bool => $line->entered_by !== IndicatorCollector::Meal, $position);

        app(SaveMonthlyReportBeneficiaries::class)->handle($report->fresh(), $filler, array_map(fn (array $row): array => [
            'kind' => $row['kind']->value,
            'age_group' => $row['age_group'] === null ? null : (string) $row['age_group'],
            'male' => 5,
            'female' => 5,
            'with_disability' => 1,
        ], BeneficiaryLayout::rows(BeneficiaryLayout::forReport($report->fresh()))));

        $this->saveAnswers($report, MonthlyReportStatus::Draft, fn (QuestionResponder $by): bool => $by !== QuestionResponder::Meal);
        $this->saveFieldValues($report);
        $this->saveActivities($report);
        $this->saveFiles($report);
    }

    private function fillMealPart(MonthlyReport $report, int $position): void
    {
        $this->saveLines($report, MonthlyReportStatus::Submitted, fn (MonthlyReportLine $line): bool => $line->entered_by === IndicatorCollector::Meal, $position);
        $this->saveAnswers($report, MonthlyReportStatus::Submitted, fn (QuestionResponder $by): bool => $by === QuestionResponder::Meal);
    }

    /**
     * @param  callable(MonthlyReportLine): bool  $ownsLine
     */
    private function saveLines(MonthlyReport $report, MonthlyReportStatus $status, callable $ownsLine, int $position): void
    {
        $split = MonthlyReportLineBuilder::attributionOf($report->template) === DonorAttribution::Split;
        $input = [];

        foreach ($report->lines()->with(['libraryIndicator', 'shares'])->orderBy('id')->get()->filter($ownsLine) as $line) {
            $input[] = $split
                ? ['id' => $line->id, 'shares' => array_values($line->shares->map(fn (MonthlyReportLineShare $share): array => [
                    'id' => $share->id, ...$this->figures($line, $share->fixed_denominator, $position),
                ])->values()->all())]
                : ['id' => $line->id, ...$this->figures($line, $line->fixed_denominator, $position)];
        }

        if ($input !== []) {
            app(SaveMonthlyReportLines::class)->handle($report->fresh(), $status, $input);
        }
    }

    /**
     * Easy figures: a count is 10 × the month's position, a ratio 5 of 10.
     *
     * @return array{value?: int, numerator?: int, denominator?: int}
     */
    private function figures(MonthlyReportLine $line, ?int $fixedDenominator, int $position): array
    {
        return match (MonthlyReportEntryKind::for($line->libraryIndicator)) {
            MonthlyReportEntryKind::Count => ['value' => 10 * $position],
            MonthlyReportEntryKind::FixedRatio => ['numerator' => min(5, $fixedDenominator ?? 5)],
            MonthlyReportEntryKind::EnteredRatio => ['numerator' => 5, 'denominator' => 10],
        };
    }

    /**
     * @param  callable(QuestionResponder): bool  $answers
     */
    private function saveAnswers(MonthlyReport $report, MonthlyReportStatus $status, callable $answers): void
    {
        $month = $report->period->format('F Y');
        $input = array_values(SaveMonthlyReportAnswers::slots($report->fresh())
            ->filter(fn (array $slot): bool => $answers($slot['question']->answered_by))
            ->map(fn (array $slot): array => [
                'question_id' => $slot['question']->id,
                'proposal_id' => $slot['proposal']?->id,
                'answer' => "Test answer for {$month} (seeded to test the donor report builder).",
            ])->all());

        if ($input !== []) {
            app(SaveMonthlyReportAnswers::class)->handle($report->fresh(), $status, $input);
        }
    }

    private function saveFieldValues(MonthlyReport $report): void
    {
        $input = array_values(SaveMonthlyReportFieldValues::slots($report->fresh())->map(fn (array $slot): array => [
            'field_id' => $slot['field']->id,
            'proposal_id' => $slot['proposal']?->id,
            'value' => match ($slot['field']->type) {
                ExtraFieldType::Number => '10',
                ExtraFieldType::Date => $report->period->setDay(15)->toDateString(),
                ExtraFieldType::YesNo => 'yes',
                ExtraFieldType::Choice => (string) ($slot['field']->options[0] ?? ''),
                default => 'Test value (seeded)',
            },
        ])->all());

        if ($input !== []) {
            app(SaveMonthlyReportFieldValues::class)->handle($report->fresh(), MonthlyReportStatus::Draft, $input);
        }
    }

    /**
     * Every activity of the month is Ongoing (an event, which cannot be,
     * is Not started with a reason), so no activity needs its own file.
     */
    private function saveActivities(MonthlyReport $report): void
    {
        $input = array_values(MonthlyReportActivities::for($report->fresh())->map(function (array $row): array {
            $kind = $row['activity']->activity_kind ?? ActivityKind::Continuous;
            $ongoing = in_array(ActivityStatus::Ongoing, ActivityStatus::allowedFor($kind), true);

            return [
                'result_id' => $row['activity']->id,
                'status' => $ongoing ? ActivityStatus::Ongoing->value : ActivityStatus::NotStarted->value,
                'reason' => $ongoing ? null : 'Planned for a later month (seeded test data).',
                'note' => $ongoing ? 'Running as planned (seeded test data).' : null,
            ];
        })->all());

        if ($input !== []) {
            app(SaveMonthlyReportActivities::class)->handle($report->fresh(), MonthlyReportStatus::Draft, $input);
        }
    }

    /**
     * One small PDF per required kind of supporting file still missing, or
     * one of the first active kind when the template asks for none.
     */
    private function saveFiles(MonthlyReport $report): void
    {
        $report = $report->fresh();
        $status = MonthlyReportSupportingFiles::status($report, $report->files()->get());
        $typeIds = $status['missing']->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($typeIds === [] && ! $status['hasFile']) {
            $typeIds = [(int) (EvidenceType::query()->active()->orderBy('id')->value('id') ?? throw new RuntimeException('No active evidence type for the supporting file.'))];
        }

        foreach ($typeIds as $typeId) {
            $upload = $this->pdf("seeded-test-file-{$typeId}-{$report->period->format('Y-m')}.pdf");

            try {
                app(SaveMonthlyReportFile::class)->handle($report->fresh(), MonthlyReportStatus::Draft, $typeId, $upload);
            } finally {
                @unlink($upload->getPathname());
            }
        }
    }

    /**
     * A tiny real PDF in the temp folder, as an upload.
     */
    private function pdf(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'drb');

        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 100]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function userOf(?int $employeeId, string $who): User
    {
        return ($employeeId === null ? null : User::query()->where('employee_id', $employeeId)->first())
            ?? throw new RuntimeException("No tracking user for {$who}.");
    }

    private function actAs(User $user): void
    {
        Auth::setUser($user);
    }

    private function setClock(?CarbonInterface $moment): void
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
    }
}
