<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Cities\AssignMealCoverage;
use App\Actions\DonorReports\AssignDonorReportResponsible;
use App\Actions\DonorReports\ComposeDonorReport;
use App\Actions\DonorReports\SaveDonorReportFile;
use App\Actions\Reports\SaveReportFile;
use App\Actions\ReportTemplates\ConfirmReportTemplate;
use App\Actions\Tasks\SaveTaskAttachment;
use App\Console\Commands\BackfillPlanIndicatorRows;
use App\Console\Commands\PlaceBackfillPlanIndicators;
use App\Enums\AssignmentStatus;
use App\Enums\DonorAttribution;
use App\Enums\IndicatorCollector;
use App\Enums\LineSchedule;
use App\Enums\MealCoverageScope;
use App\Enums\MonthlyReportEntryKind;
use App\Enums\MonthlyReportStatus;
use App\Enums\ProposalStatus;
use App\Enums\ReportingPeriod;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Models\Activity;
use App\Models\DonorReport;
use App\Models\HrEmployee;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportFile;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplatePlacement;
use App\Models\Task;
use App\Models\User;
use App\Support\DonorReportFiles;
use App\Support\DonorReportResponsibles;
use App\Support\Locations\MonthlyReportsAtRows;
use App\Support\MonthlyReportGenerator;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportMirrors;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use App\Support\ReportTemplatePrefiller;
use App\Support\Slots;
use App\Support\StoredFiles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fills the record pages the demo data leaves with empty panels:
 *
 * 1. Report templates: targets that belong to one center get their place
 *    through the app's Y-08 backfill (PlaceBackfillPlanIndicators, limited
 *    to them), then every donor-approved proposal with a location row at
 *    a set place (a center, or field work) is pre-filled by the real
 *    ReportTemplatePrefiller, which creates the pending templates, their
 *    lines, the bank questions and the report_template_placements rows. The
 *    signed-in administrator (the Super Admin whose HR first name is
 *    "Youssef", else the first Super Admin) is made MEAL officer
 *    (AssignMealCoverage) of the set places of the pending templates and of
 *    the governorates of the others that have no officer yet, so they appear
 *    in his "Templates to confirm" queue.
 *    Then the center templates are confirmed (ConfirmReportTemplate) except
 *    the newest three, which stay in his queue, and their months up to
 *    November 2026 are filled as MonthlyMatrixDemoSeeder fills them
 *    (validated, then one returned, one submitted and an empty draft);
 *    Every target first gets its row and place through the app's Y-10 and
 *    Y-08 backfills, and every active or approved row of a donor-approved
 *    proposal gets a confirmed template at its place (created the
 *    MonthlyMatrixDemoSeeder way where none exists), so its months are
 *    filled too. MonthlyReportShowcaseSeeder then adds answers, files,
 *    risks and breakdowns to them.
 * 2. Narrative reports: every report of its own (not a monthly-report
 *    mirror, whose page shows no files) gets a supporting file and the
 *    narrative fields its page shows. Drafts go through SaveReportFile; the
 *    others are stored the same way through StoredFiles.
 * 3. Donor reports: a responsible (AssignDonorReportResponsible), notes, a
 *    snapshot composed by ComposeDonorReport for the grant up to the due
 *    month, and a delivered file (SaveDonorReportFile; a submitted report
 *    refuses uploads, so its file is stored through DonorReportFiles::store).
 * 4. Tasks: one attachment on every task (SaveTaskAttachment).
 *
 * No user holds the MEAL role in the demo data, so the actions run with
 * every ability granted for this process only (Gate::before); validation
 * still applies. Notifications are faked for the run and restored after;
 * nothing records activity. Small real PDFs are encrypted on the local disk.
 *
 * Not part of DatabaseSeeder. Run it by hand:
 *
 *     php artisan db:seed --class=RecordReportShowcaseSeeder
 *
 * Safe to run again: a template the prefiller already made is matched, a
 * coverage already held is a no-op, and a report, donor report or task that
 * already has a file, snapshot or text is skipped.
 */
class RecordReportShowcaseSeeder extends Seeder
{
    private const KEPT_PENDING = 3;

    private const LAST_MONTH = '2026-11-01';

    private bool $grantsEverything = false;

    private int $administratorId;

    /** @var list<string> */
    private array $skipped = [];

    public function run(): void
    {
        $administrator = $this->administrator();

        if ($administrator === null) {
            $this->command?->warn('No Super Admin to act as: nothing was seeded.');

            return;
        }

        $this->administratorId = $administrator->id;
        mt_srand(2028);
        $notifications = Notification::getFacadeRoot();
        Notification::fake();
        Gate::before(fn (): ?bool => $this->grantsEverything ? true : null);
        $this->grantsEverything = true;

        try {
            Model::unguarded(fn () => Activity::withoutRecording(function () use ($administrator): void {
                $this->actAs($administrator->id);
                $this->placeTargets();
                $this->prefillTemplates();
                $this->coverTemplatesFor($administrator);
                $this->confirmCenterTemplates();
                $this->coverActiveRows($administrator);
                $this->fillCenterReports($administrator);
                $this->fillNarrativeReports();
                $this->fillDonorReports($administrator);
                $this->fillTasks();
            }));
        } finally {
            $this->grantsEverything = false;
            Auth::logout();
            Notification::swap($notifications);
        }

        foreach (array_unique($this->skipped) as $reason) {
            $this->command?->warn($reason);
        }

        $this->call(MonthlyReportShowcaseSeeder::class);
    }

    /**
     * Confirms the pending templates at a center, every pending line with
     * them, as their MEAL officer would (ConfirmReportTemplate, which also
     * generates the months through its listener). The newest
     * KEPT_PENDING stay pending so the "to confirm" queue keeps work.
     */
    private function confirmCenterTemplates(): void
    {
        $pending = ReportTemplate::query()
            ->whereNotNull('center_id')
            ->where('status', ReportTemplateStatus::Pending->value)
            ->orderBy('id')
            ->get();

        foreach ($pending->slice(0, max(0, $pending->count() - self::KEPT_PENDING)) as $template) {
            try {
                app(ConfirmReportTemplate::class)->handle($template, $template->lines()->where('status', ReportTemplateLineStatus::Pending->value)->pluck('id')->all());
            } catch (ValidationException $exception) {
                $this->skipped[] = "Template {$template->id} could not be confirmed: {$exception->getMessage()}";
            }
        }
    }

    /**
     * Monthly reports from the template window's first month to November 2026
     * on every confirmed template a proposal has joined, filled the way
     * MonthlyMatrixDemoSeeder fills them: the latest month a draft with no
     * figures, the one before submitted, the one before that returned, the
     * rest validated. A month that already carries figures or a decision is
     * left alone.
     */
    private function fillCenterReports(User $administrator): void
    {
        $templates = ReportTemplate::query()
            ->where('status', ReportTemplateStatus::Confirmed->value)
            ->whereHas('proposals')
            ->with('program:id,donor_attribution')
            ->orderBy('id')
            ->get();

        foreach ($templates as $template) {
            $window = app(MonthlyReportGenerator::class)->windowOf($template);

            if ($window === null) {
                $this->skipped[] = "Template {$template->id} has no grant period: no monthly reports.";

                continue;
            }

            $from = $window[0]->startOfMonth();
            $to = CarbonImmutable::parse(self::LAST_MONTH)->min($window[1]->startOfMonth());

            if ($to->lt($from)) {
                continue;
            }

            app(MonthlyReportGenerator::class)->generate($template, $from, $to);
            $preparerId = $this->preparerOf($template);
            $reports = $template->monthlyReports()->whereBetween('period', [$from->toDateString(), $to->toDateString()])->orderBy('period')->get();
            $attribution = MonthlyReportLineBuilder::attributionOf($template);
            $mirrors = app(MonthlyReportMirrors::class);

            foreach ($reports->values() as $index => $report) {
                $fromEnd = $reports->count() - 1 - $index;

                if ($report->status !== MonthlyReportStatus::Draft || $report->returned_at !== null || $report->lines()->whereNotNull('value')->exists()) {
                    continue;
                }

                app(MonthlyReportLineBuilder::class)->build($report);

                if ($fromEnd === 0) {
                    continue;
                }

                $lines = $report->lines()->with(['libraryIndicator', 'shares.mirror', 'shares.planIndicator.indicator'])->get();

                if ($lines->isEmpty()) {
                    continue;
                }

                foreach ($lines as $line) {
                    $this->fillLine($line, $attribution, $preparerId);
                }

                $lines->each(fn (MonthlyReportLine $line) => $mirrors->sync($report, $line->shares, $preparerId, createMissing: true));

                $submittedAt = CarbonImmutable::parse($report->period)->endOfMonth()->addDays(3)->setTime(10, 0);
                $state = match ($fromEnd) {
                    1 => MonthlyReportStatus::Submitted,
                    2 => 'returned',
                    default => MonthlyReportStatus::Validated,
                };

                $report->forceFill([
                    'status' => $state === 'returned' ? MonthlyReportStatus::Draft : $state,
                    'prepared_by' => $preparerId,
                    'submitted_at' => $submittedAt,
                    'submitted_by' => $preparerId,
                    'validated_at' => $state === MonthlyReportStatus::Validated ? $submittedAt->addDays(4) : null,
                    'validated_by' => $state === MonthlyReportStatus::Validated ? $administrator->id : null,
                    'returned_at' => $state === 'returned' ? $submittedAt->addDays(2) : null,
                    'returned_by' => $state === 'returned' ? $administrator->id : null,
                    'return_reason' => $state === 'returned' ? 'الأرقام لا تطابق قوائم الحضور المرفقة، يرجى المراجعة.' : null,
                ])->save();

                $mirrors->moveTo($report, $state === 'returned' ? null : $submittedAt->startOfDay());
            }
        }
    }

    /**
     * A user responsible for one of the template's rows, else the first
     * user other than the administrator.
     */
    private function preparerOf(ReportTemplate $template): int
    {
        $employeeIds = app(MonthlyReportPreparers::class)->responsibleEmployeeIds($template);
        $userId = User::query()->whereIn('employee_id', $employeeIds)->whereKeyNot($this->administratorId)->orderBy('id')->value('id')
            ?? User::query()->whereKeyNot($this->administratorId)->orderBy('id')->value('id');

        return (int) $userId;
    }

    /**
     * Fake figures for one line, as MonthlyMatrixDemoSeeder::fillLine(): a
     * month's slice of each target (counts) or a 60–95 % ratio.
     */
    private function fillLine(MonthlyReportLine $line, DonorAttribution $attribution, int $actorId): void
    {
        $library = $line->libraryIndicator;
        $kind = MonthlyReportEntryKind::for($library);
        $multiplier = MonthlyReportEntryKind::multiplierFor($library);

        $figures = function (MonthlyReportLineShare $share) use ($kind, $multiplier): array {
            if ($kind === MonthlyReportEntryKind::Count) {
                $monthly = max(1, (float) $share->planIndicator->target / 12);

                return ['value' => round($monthly * mt_rand(60, 130) / 100), 'numerator' => null, 'denominator' => null, 'not_measured' => false];
            }

            $denominator = (float) ($share->fixed_denominator ?? mt_rand(20, 60));
            $numerator = round($denominator * mt_rand(60, 95) / 100);

            return ['value' => round($numerator / $denominator * $multiplier, 2), 'numerator' => $numerator, 'denominator' => $denominator, 'not_measured' => false];
        };

        if ($attribution === DonorAttribution::Shared) {
            $lineFigures = $figures($line->shares->first());
            $line->shares->each(fn (MonthlyReportLineShare $share) => $share->fill($lineFigures)->save());
        } else {
            $line->shares->each(fn (MonthlyReportLineShare $share) => $share->fill($figures($share))->save());
            $numerator = $line->shares->sum(fn (MonthlyReportLineShare $share): float => (float) $share->numerator);
            $denominator = $line->shares->sum(fn (MonthlyReportLineShare $share): float => (float) $share->denominator);
            $lineFigures = $kind === MonthlyReportEntryKind::Count
                ? ['value' => $line->shares->sum(fn (MonthlyReportLineShare $share): float => (float) $share->value), 'numerator' => null, 'denominator' => null, 'not_measured' => false]
                : ['value' => $denominator > 0 ? round($numerator / $denominator * $multiplier, 2) : null, 'numerator' => $numerator, 'denominator' => $denominator, 'not_measured' => false];
        }

        $line->fill([...$lineFigures, 'filled_by' => $actorId])->save();
    }

    /**
     * The Super Admin named Youssef in HR, else the first Super Admin.
     */
    private function administrator(): ?User
    {
        $admins = User::query()->role('Super Admin')->whereNotNull('employee_id')->orderBy('id')->get();
        $youssef = HrEmployee::query()->whereKey($admins->pluck('employee_id')->all())->where('first_name_en', 'Youssef')->value('id');

        return $admins->firstWhere('employee_id', $youssef) ?? $admins->first();
    }

    /**
     * Runs the check as the app would, without the seeding grant.
     *
     * @param  callable(): bool  $check
     */
    private function withoutGrant(callable $check): bool
    {
        $this->grantsEverything = false;

        try {
            return $check();
        } finally {
            $this->grantsEverything = true;
        }
    }

    private function actAs(int $userId): void
    {
        Auth::setUser(User::query()->findOrFail($userId));
    }

    /**
     * Gives every target its row and place the way the app does: the Y-10
     * row backfill (`targets:row-backfill`) links proposal targets to their
     * location row and takes the row's place, then the Y-08 backfill
     * (`targets:place-backfill`) places what is left from its old project
     * (city and program, no center when the row has none). Targets the backfill
     * cannot place without guessing (`disagree`) are left alone.
     */
    private function placeTargets(): void
    {
        $rows = app(BackfillPlanIndicatorRows::class);
        $rows->apply($rows->plan());

        $places = app(PlaceBackfillPlanIndicators::class);
        $places->apply(array_filter($places->plan(), fn (array $row): bool => ! $row['disagree']));
    }

    /**
     * Makes sure every row of a donor-approved proposal whose responsible
     * accepted it, and that has not stopped, has a confirmed template at its
     * place (MonthlyReportsAtRows matches
     * them by place): a pending one is confirmed (ConfirmReportTemplate)
     * unless it is one of the kept pending ones; where none exists one is
     * created, joined by the row's proposal and given a confirmed monthly
     * line per placed, library-linked target of the row, as
     * MonthlyMatrixDemoSeeder::templateAt() and addTemplateLines() do.
     */
    private function coverActiveRows(User $administrator): void
    {
        $kept = $this->keptPendingIds();
        $approved = array_map(fn (ProposalStatus $status): string => $status->value, ProposalStatus::approvedByDonor());
        $rows = ProposalLocation::query()
            ->whereHas('ownerAssignment', fn (Builder $assignment) => $assignment->where('status', AssignmentStatus::Acknowledged->value))
            ->whereNot(fn (Builder $stopped) => $stopped->stopped())
            ->whereNotNull('program_id')
            ->whereHas('proposal', fn ($query) => $query->whereIn('status', $approved))
            ->with('centers')
            ->orderBy('id')
            ->get();
        $templatesByRow = app(MonthlyReportsAtRows::class)->templateIdsByRow($rows);

        foreach ($rows as $row) {
            $templates = ReportTemplate::query()->whereKey($templatesByRow[$row->id] ?? [])->orderBy('id')->get();

            if ($templates->contains(fn (ReportTemplate $template): bool => $template->isConfirmed())) {
                continue;
            }

            $confirmable = $templates->reject(fn (ReportTemplate $template): bool => in_array($template->id, $kept, true));

            if ($templates->isNotEmpty() && $confirmable->isEmpty()) {
                $this->skipped[] = "Row {$row->id} only has templates kept pending for the MEAL queue: no monthly reports.";

                continue;
            }

            foreach ($confirmable as $template) {
                try {
                    app(ConfirmReportTemplate::class)->handle($template, $template->lines()->where('status', ReportTemplateLineStatus::Pending->value)->pluck('id')->all());
                } catch (ValidationException $exception) {
                    $this->skipped[] = "Template {$template->id} could not be confirmed: {$exception->getMessage()}";
                }
            }

            if ($templates->isEmpty()) {
                foreach (app(PlaceBridge::class)->placesOfProposal($row->proposal()->firstOrFail()) as $place) {
                    if ($place->cityId === $row->city_id && $place->programId === $row->program_id
                        && ($place->cityWide ? $row->city_wide : ($place->centerId === null ? $row->centerIds() === [] : in_array($place->centerId, $row->centerIds(), true)))) {
                        $this->createTemplateAt($place, $row, $administrator);
                    }
                }
            }
        }
    }

    /**
     * The newest KEPT_PENDING pending center templates, left for the MEAL
     * officer's "to confirm" queue.
     *
     * @return list<int>
     */
    private function keptPendingIds(): array
    {
        return array_map(intval(...), ReportTemplate::query()
            ->whereNotNull('center_id')
            ->where('status', ReportTemplateStatus::Pending->value)
            ->orderByDesc('id')
            ->limit(self::KEPT_PENDING)
            ->pluck('id')
            ->all());
    }

    private function createTemplateAt(ReportPlace $place, ProposalLocation $row, User $administrator): void
    {
        $template = new ReportTemplate;
        $template->forceFill([
            'city_id' => $place->cityId,
            'program_id' => $place->programId,
            'center_id' => $place->centerId,
            'city_wide' => $place->cityWide,
            'status' => ReportTemplateStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmed_by' => $administrator->id,
        ])->save();
        $template->proposals()->attach($row->proposal_id, ['joined_at' => now(), 'joined_by' => $administrator->id]);

        $window = app(MonthlyReportGenerator::class)->windowOf($template);
        $targets = PlanIndicator::query()
            ->where('proposal_location_id', $row->id)
            ->whereHas('indicator', fn ($query) => $query->whereNotNull('library_indicator_id'))
            ->orderBy('id')
            ->get();

        foreach ($targets->filter(fn (PlanIndicator $target): bool => $target->coversPlace($place)) as $target) {
            ReportTemplateLine::query()->firstOrCreate(
                ['report_template_id' => $template->id, 'plan_indicator_id' => $target->id],
                [
                    'status' => ReportTemplateLineStatus::Confirmed,
                    'schedule' => LineSchedule::Monthly,
                    'entered_by' => IndicatorCollector::ProjectTeam,
                    'effective_from' => $window[0] ?? null,
                    'effective_to' => $window[1] ?? null,
                    'confirmed_at' => now(),
                    'confirmed_by' => $administrator->id,
                ],
            );
        }
    }

    /**
     * Pre-fill every donor-approved proposal that has a row at a set place,
     * as a donor approval does.
     */
    private function prefillTemplates(): void
    {
        $approved = array_map(fn (ProposalStatus $status): string => $status->value, ProposalStatus::approvedByDonor());

        $proposalIds = ProposalLocation::query()
            ->whereNotNull('program_id')
            ->where(fn ($query) => $query->where('city_wide', true)->orWhereHas('centers'))
            ->whereHas('proposal', fn ($query) => $query->whereIn('status', $approved))
            ->distinct()
            ->orderBy('proposal_id')
            ->pluck('proposal_id');

        foreach (Proposal::query()->whereKey($proposalIds->all())->orderBy('id')->get() as $proposal) {
            app(ReportTemplatePrefiller::class)->prefillForProposal($proposal);
        }
    }

    /**
     * Puts the templates waiting for confirmation in the administrator's
     * queue: place coverage at a set place, city coverage where the
     * governorate has no officer yet. An existing officer is never replaced.
     */
    private function coverTemplatesFor(User $administrator): void
    {
        $waiting = ReportTemplate::query()
            ->where(fn ($query) => $query->where('status', ReportTemplateStatus::Pending->value)
                ->orWhereHas('lines', fn ($lines) => $lines->where('status', 'pending')))
            ->orderBy('id')
            ->get();
        $placements = ReportTemplatePlacement::query()->where('status', 'pending')->orderBy('id')->get();

        $places = [
            ...$waiting->map(fn (ReportTemplate $template) => $template->place())->all(),
            ...$placements->map(fn (ReportTemplatePlacement $placement) => $placement->place())->all(),
        ];

        foreach ($places as $place) {
            if (! $place->isUnset()) {
                $taken = MealCoverageAssignment::query()->where('scope_key', 'place:'.$place->key())->value('employee_id');

                if ($taken === null || (int) $taken === $administrator->employee_id) {
                    app(AssignMealCoverage::class)->handle(MealCoverageScope::Place, [
                        'city_id' => $place->cityId,
                        'program_id' => $place->programId,
                        'center_id' => $place->centerId,
                        'city_wide' => $place->cityWide,
                    ], (int) $administrator->employee_id);
                }

                continue;
            }

            if (MealCoverageAssignment::query()->where('scope_type', MealCoverageScope::City->value)->where('city_id', $place->cityId)->doesntExist()) {
                app(AssignMealCoverage::class)->handle(MealCoverageScope::City, $place->cityId, (int) $administrator->employee_id);
            }
        }
    }

    /**
     * A supporting file and the narrative on every report of its own.
     */
    private function fillNarrativeReports(): void
    {
        $reports = Report::query()->withoutGlobalScopes()->whereNull('monthly_report_id')->with('planIndicator.indicator:id,name')->orderBy('id')->get();

        foreach ($reports->values() as $index => $report) {
            $this->writeNarrative($report, $index);

            if ($report->files()->exists()) {
                continue;
            }

            $this->actAs($report->user_id ?? $this->administratorId);
            $date = CarbonImmutable::parse($report->period_end ?? $report->planned_date ?? now())->toDateString();
            $upload = $this->fakeUpload('attendance-sheet-'.$report->id.'.pdf');

            try {
                if ($this->withoutGrant(fn (): bool => Gate::allows('update', $report))) {
                    app(SaveReportFile::class)->handle($report, null, $upload, ['fileDisplayName' => 'Attendance sheet', 'fileDate' => $date]);
                } else {
                    StoredFiles::save(new ReportFile(['report_id' => $report->id]), $upload, 'report-files/'.$report->id, 'Attendance sheet', ['date' => $date], [], 'report file');
                }
            } finally {
                $this->forgetUpload($upload);
            }
        }
    }

    /**
     * The narrative fields the report page shows, where still empty.
     */
    private function writeNarrative(Report $report, int $seed): void
    {
        $texts = [
            'narrative_report_notes' => ['أُدخلت الأرقام من قوائم الحضور الموقّعة وراجعها منسّق المشروع.', 'الأرقام مأخوذة من سجل المستفيدين الشهري بعد إزالة التكرار.'],
            'key_achievements' => ['وصل النشاط إلى عدد أكبر من المستفيدين مما خُطط له، وشاركت النساء بنسبة جيدة.', 'افتُتحت نقطة خدمة جديدة وبدأ العمل فيها خلال أسبوع.', 'أنهى المشاركون التدريب بنسبة نجاح مرتفعة.'],
            'challenges' => ['تأخر توريد بعض المواد بسبب إغلاق الطرق.', 'انقطاع الكهرباء أثّر على مواعيد الجلسات.', 'صعوبة الوصول إلى بعض القرى في أيام المطر.'],
            'lessons_learned' => ['التنسيق المبكر مع المجتمع المحلي يرفع الحضور.', 'تقسيم المشاركين إلى مجموعات صغيرة يحسن المتابعة.'],
            'next_period_plans' => ['متابعة المستفيدين ميدانياً وتوسيع النشاط إلى حي جديد.', 'تنظيم جلسات متابعة وتقييم رضا المستفيدين.'],
        ];

        $missing = [];

        foreach ($texts as $field => $pool) {
            if ($report->{$field} === null) {
                $missing[$field] = $pool[$seed % count($pool)];
            }
        }

        if ($missing !== []) {
            $report->forceFill($missing)->save();
        }
    }

    /**
     * Responsible, notes, a composed snapshot and a delivered file on every
     * donor report.
     */
    private function fillDonorReports(User $administrator): void
    {
        $composer = app(ComposeDonorReport::class);

        foreach (DonorReport::query()->with('donorProposal.proposal.donor')->orderBy('id')->get() as $report) {
            if ($report->responsible_employee_id === null) {
                $employeeId = Slots::holderOf(DonorReportResponsibles::slotFor($report->type)) ?? $administrator->employee_id;
                app(AssignDonorReportResponsible::class)->handle($report, $employeeId, $administrator);
            }

            if ($report->notes === null) {
                $report->forceFill(['notes' => 'أُعدّ التقرير من التقارير الشهرية المعتمدة وقوائم الحضور، وراجعه فريق المتابعة والتقييم.'])->save();
            }

            if ($report->snapshot === null) {
                $this->composeSnapshot($report, $composer, $administrator);
            }

            if ($report->media()->exists()) {
                continue;
            }

            $upload = $this->fakeUpload('donor-report-'.$report->id.'.pdf');

            try {
                if ($report->isSubmitted()) {
                    DonorReportFiles::store($report, $upload);
                } else {
                    app(SaveDonorReportFile::class)->handle($report, $upload, $administrator);
                }
            } finally {
                $this->forgetUpload($upload);
            }
        }
    }

    /**
     * The snapshot the builder would save for the grant up to the month
     * before the due date.
     */
    private function composeSnapshot(DonorReport $report, ComposeDonorReport $composer, User $administrator): void
    {
        $proposal = $report->donorProposal?->proposal;

        if ($proposal === null || $proposal->actual_date_begin === null || $proposal->effectiveDateEnd() === null) {
            $this->skipped[] = 'Donor reports without grant dates keep no snapshot (the builder refuses them).';

            return;
        }

        try {
            $proposal = $composer->eligibleProposal($proposal->id, $administrator);
        } catch (Throwable) {
            $this->skipped[] = 'Donor reports of self-funded, payroll or unapproved grants keep no snapshot (the builder refuses them).';

            return;
        }

        $start = CarbonImmutable::parse($proposal->actual_date_begin)->startOfMonth();
        $end = CarbonImmutable::parse($report->due_on)->subMonthNoOverflow()->endOfMonth()->startOfDay();
        $grantEnd = CarbonImmutable::parse($proposal->effectiveDateEnd())->startOfDay();
        $end = $end->gt($grantEnd) ? $grantEnd : $end;

        if ($end->lt($start)) {
            $end = $start->endOfMonth()->startOfDay();
        }

        // Several reports of one agreement can share a window: each then
        // takes the next version, as SaveDonorReportSnapshot numbers them.
        $latestVersion = DonorReport::query()
            ->where('donor_proposal_id', $report->donor_proposal_id)
            ->where('type', $report->type->value)
            ->whereDate('period_start', $start->toDateString())
            ->whereDate('period_end', $end->toDateString())
            ->max('version');

        $report->forceFill([
            'period_type' => ReportingPeriod::Custom,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'version' => $latestVersion === null ? $report->version : (int) $latestVersion + 1,
            'snapshot' => $composer->snapshot($proposal, ReportingPeriod::Custom, $start, $end, $administrator),
        ])->save();
    }

    /**
     * One attachment on every task that has none, uploaded by its creator.
     */
    private function fillTasks(): void
    {
        $tasks = Task::query()->withoutGlobalScopes()->whereDoesntHave('attachments')->orderBy('id')->get();

        foreach ($tasks as $task) {
            $this->actAs($task->created_by ?? $this->administratorId);
            $upload = $this->fakeUpload('task-'.$task->id.'.pdf');

            try {
                app(SaveTaskAttachment::class)->handle($task, null, $upload, [
                    'fileDisplayName' => 'Work notes',
                    'fileDate' => CarbonImmutable::parse($task->start_date ?? $task->created_at ?? now())->toDateString(),
                ]);
            } finally {
                $this->forgetUpload($upload);
            }
        }
    }

    /**
     * A tiny real PDF in the temp folder, as an upload.
     */
    private function fakeUpload(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'rrs');

        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 100]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function forgetUpload(UploadedFile $upload): void
    {
        @unlink($upload->getPathname());
    }
}
