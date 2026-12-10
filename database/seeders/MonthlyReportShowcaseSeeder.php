<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\MonthlyReports\DecideMonthlyReportReopen;
use App\Actions\MonthlyReports\RequestMonthlyReportReopen;
use App\Actions\MonthlyReports\SaveMonthlyReportActivities;
use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Actions\MonthlyReports\SaveMonthlyReportFile;
use App\Actions\MonthlyReports\SaveMonthlyReportRisks;
use App\Actions\ReportTemplates\SaveReportTemplateLine;
use App\Actions\ReportTemplates\SaveReportTemplateQuestion;
use App\Enums\ActivityKind;
use App\Enums\ActivityStatus;
use App\Enums\DonorAttribution;
use App\Enums\Gender;
use App\Enums\IndicatorCollector;
use App\Enums\IndicatorMeasure;
use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Enums\ProposalStatus;
use App\Enums\ReopenRequestStatus;
use App\Enums\ResultType;
use App\Enums\TemplatePlacementStatus;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportActivityEntry;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineBreakdown;
use App\Models\MonthlyReportLineShare;
use App\Models\MonthlyReportReopenRequest;
use App\Models\MonthlyReportRisk;
use App\Models\NarrativeQuestion;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplatePlacement;
use App\Models\ReportTemplateQuestion;
use App\Models\Result;
use App\Models\Risk;
use App\Models\User;
use App\Support\MonthlyReportActivities;
use App\Support\MonthlyReportActivityStatuses;
use App\Support\MonthlyReportRisks;
use App\Support\StoredFiles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Fills the monthly-report panels the matrix demo leaves empty, on the
 * reports MonthlyMatrixDemoSeeder made:
 *
 * 1. Report templates: the bank's narrative questions copied onto every
 *    template (as the prefiller does), one template-own question added with
 *    SaveReportTemplateQuestion, required evidence types on two lines of each
 *    template (SaveReportTemplateLine), and the placements of every joined
 *    proposal ("created") plus a "pending" one for each approved proposal
 *    that shares a place with a joined template.
 * 2. Monthly reports: activity entries (drafts through
 *    SaveMonthlyReportActivities) and the statuses validated months confirm
 *    (MonthlyReportActivityStatuses::confirm), "Update risks" answers (drafts
 *    through SaveMonthlyReportRisks; three logframe risks are added to a
 *    report proposal that has activities but no risks), narrative answers
 *    (drafts through SaveMonthlyReportAnswers), evidence files (drafts through
 *    SaveMonthlyReportFile; small fake PDFs and PNGs, encrypted on the local
 *    disk by StoredFiles), male / female breakdowns on one count indicator per
 *    template (its library entry is marked disaggregated), and reopen
 *    requests: pending and denied through the actions, granted seeded
 *    directly so the report stays validated.
 *
 * Submitted and validated reports refuse edits, so their rows are written
 * directly in the shape the actions write. No user holds the MEAL or
 * Managers roles in the demo data, so the actions run with every ability
 * granted for this process only (Gate::before); validation and the state
 * locks still apply. Reuses existing users, never creates HR people.
 *
 * Not part of DatabaseSeeder. Run it by hand:
 *
 *     php artisan db:seed --class=MonthlyReportShowcaseSeeder
 *
 * Safe to run again: every block skips a template, line, report or risk
 * that already carries its rows.
 */
class MonthlyReportShowcaseSeeder extends Seeder
{
    private const TEMPLATE_QUESTION_AR = 'ما مدى تقدّم ربط المستفيدين بالأسواق وفرص العمل هذا الشهر؟';

    private const TEMPLATE_QUESTION_EN = 'How did links between beneficiaries and markets or jobs progress this month?';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==';

    private bool $grantsEverything = false;

    private int $preparerId;

    private int $deciderId;

    /** @var Collection<int, EvidenceType> */
    private Collection $evidenceTypes;

    public function run(): void
    {
        $preparerId = MonthlyReport::query()->whereNotNull('prepared_by')->orderBy('id')->value('prepared_by')
            ?? User::query()->orderBy('id')->value('id');
        $deciderId = User::query()->role('Super Admin')->whereKeyNot($preparerId)->orderBy('id')->value('id')
            ?? User::query()->whereKeyNot($preparerId)->orderBy('id')->value('id');

        if ($preparerId === null || $deciderId === null || MonthlyReport::query()->doesntExist()) {
            $this->command?->warn('No monthly reports or users to work with: run MonthlyMatrixDemoSeeder first.');

            return;
        }

        $this->preparerId = (int) $preparerId;
        $this->deciderId = (int) $deciderId;
        $this->evidenceTypes = EvidenceType::query()->active()->orderBy('id')->get();

        mt_srand(2027);
        Gate::before(fn (): ?bool => $this->grantsEverything ? true : null);
        $this->grantsEverything = true;

        try {
            Model::unguarded(fn () => Activity::withoutRecording(function (): void {
                $this->actAs($this->deciderId);
                $this->copyBankQuestions();
                $this->addTemplateQuestion();
                $this->requireEvidence();
                $this->recordPlacements();
                $this->addLogframeRisks();

                foreach ($this->reports() as $report) {
                    $this->fillActivities($report);
                    $this->fillRisks($report);
                    $this->fillAnswers($report);
                    $this->fillFiles($report);
                }

                $this->syncRiskAnswers();
                $this->fillBreakdowns();
                $this->fillReopenRequests();
            }));
        } finally {
            $this->grantsEverything = false;
            Auth::logout();
        }
    }

    /**
     * @return Collection<int, MonthlyReport>
     */
    private function reports(): Collection
    {
        return MonthlyReport::query()->with('template')->orderBy('period')->orderBy('report_template_id')->get();
    }

    private function actAs(int $userId): void
    {
        Auth::setUser(User::query()->findOrFail($userId));
    }

    /**
     * The bank's active questions on every template that has none of them
     * yet, as ReportTemplatePrefiller::copyQuestions() copies them.
     */
    private function copyBankQuestions(): void
    {
        $bank = NarrativeQuestion::query()->active()->ordered()->get(['id', 'text_ar', 'text_en', 'frequency', 'sort_order']);

        foreach (ReportTemplate::query()->orderBy('id')->get() as $template) {
            if ($template->questions()->whereNotNull('narrative_question_id')->exists()) {
                continue;
            }

            $template->questions()->createMany($bank->map(fn (NarrativeQuestion $question): array => [
                'narrative_question_id' => $question->id,
                'text_ar' => $question->text_ar,
                'text_en' => $question->text_en,
                'frequency' => $question->frequency,
                'sort_order' => $question->sort_order,
            ])->all());
        }
    }

    /**
     * One question of MEAL's own on the template with the most lines.
     */
    private function addTemplateQuestion(): void
    {
        $template = ReportTemplate::query()->withCount('lines')->orderByDesc('lines_count')->orderBy('id')->first();

        if ($template === null || $template->questions()->where('text_ar', self::TEMPLATE_QUESTION_AR)->exists()) {
            return;
        }

        app(SaveReportTemplateQuestion::class)->handle($template, null, [
            'text_ar' => self::TEMPLATE_QUESTION_AR,
            'text_en' => self::TEMPLATE_QUESTION_EN,
            'frequency' => NarrativeQuestionFrequency::Monthly->value,
        ]);
    }

    /**
     * Attendance sheets on each template's first line, beneficiary lists on
     * its second, through MEAL's line editor.
     */
    private function requireEvidence(): void
    {
        if ($this->evidenceTypes->isEmpty()) {
            return;
        }

        $wanted = [$this->evidenceTypes->first()->id, ($this->evidenceTypes->get(2) ?? $this->evidenceTypes->last())->id];

        foreach (ReportTemplate::query()->orderBy('id')->get() as $template) {
            $lines = $template->lines()->where('status', '!=', 'retired')->orderBy('id')->limit(2)->get();

            foreach ($lines->values() as $index => $line) {
                if ($line->evidenceTypes()->exists()) {
                    continue;
                }

                if ($line->updated_at === null) {
                    $line->touch();
                }

                app(SaveReportTemplateLine::class)->handle($template, $line->id, [
                    'schedule' => $line->schedule->value,
                    'schedule_months' => $line->schedule_months ?? [],
                    'once_after_months' => $line->once_after_months,
                    'entered_by' => $line->entered_by->value,
                    'evidence_type_ids' => [$wanted[$index]],
                    'fixed_denominator' => $line->fixed_denominator,
                    'expected_updated_at' => $line->updated_at?->toDateTimeString(),
                ]);
            }
        }
    }

    /**
     * A "created" placement for every proposal joined to a template at a
     * place its location rows hold, and a "pending" one for every approved
     * proposal with a row at such a place that is not joined (the MEAL queue's
     * join-or-create choice).
     */
    private function recordPlacements(): void
    {
        $approved = array_map(fn (ProposalStatus $status): string => $status->value, ProposalStatus::approvedByDonor());

        foreach (ReportTemplate::query()->whereHas('proposals')->with('proposals:id')->orderBy('id')->get() as $template) {
            $place = $template->place();

            if ($place->isUnset()) {
                continue;
            }

            $joined = $template->proposals->modelKeys();
            $rows = ProposalLocation::query()
                ->where('city_id', $place->cityId)
                ->where('program_id', $place->programId)
                ->where('city_wide', $place->cityWide)
                ->whereHas('proposal', fn ($query) => $query->whereIn('status', $approved))
                ->orderBy('id')
                ->get(['id', 'proposal_id']);

            foreach ($rows->unique('proposal_id') as $row) {
                if (ReportTemplatePlacement::query()->where('proposal_id', $row->proposal_id)->atPlace($place)->exists()) {
                    continue;
                }

                $isJoined = in_array($row->proposal_id, $joined, true);
                $placement = new ReportTemplatePlacement;
                $placement->forceFill([
                    'proposal_id' => $row->proposal_id,
                    'city_id' => $place->cityId,
                    'program_id' => $place->programId,
                    'center_id' => $place->centerId,
                    'city_wide' => $place->cityWide,
                    'status' => $isJoined ? TemplatePlacementStatus::Created : TemplatePlacementStatus::Pending,
                    'report_template_id' => $isJoined ? $template->id : null,
                    'decided_at' => $isJoined ? ($template->confirmed_at ?? now()) : null,
                    'decided_by' => $isJoined ? $template->confirmed_by : null,
                ])->save();
            }
        }
    }

    /**
     * Three logframe risks on each report proposal that has activities but no
     * logframe risk, so the "Update risks" line has something to list.
     */
    private function addLogframeRisks(): void
    {
        $proposalIds = DB::table('proposal_report_template')->distinct()->pluck('proposal_id')->map(fn (mixed $id): int => (int) $id);

        $risks = [
            ['name' => 'تأخر توريد المعدات والمواد التدريبية', 'name_en' => 'Training equipment and materials arrive late', 'likelihood' => 3, 'severity' => 3, 'solution' => 'Order early and keep a second supplier on standby.'],
            ['name' => 'انقطاع الكهرباء المتكرر في المركز', 'name_en' => 'Frequent power cuts at the centre', 'likelihood' => 4, 'severity' => 2, 'solution' => 'Schedule practical sessions around the solar backup.'],
            ['name' => 'انسحاب متدربين بسبب ظروف العمل', 'name_en' => 'Trainees drop out for work reasons', 'likelihood' => 2, 'severity' => 3, 'solution' => 'Offer evening groups and follow up absentees weekly.'],
        ];

        foreach ($proposalIds as $proposalId) {
            $outputs = Result::query()->where('proposal_id', $proposalId)->where('type', ResultType::Output->value)->orderBy('id')->pluck('id')->values();
            $hasActivities = Result::query()->where('proposal_id', $proposalId)->where('type', ResultType::Activity->value)->exists();

            if (! $hasActivities || Risk::query()->where('proposal_id', $proposalId)->whereNull('proposal_location_id')->exists()) {
                continue;
            }

            foreach ($risks as $index => $risk) {
                Risk::query()->create([...$risk, 'proposal_id' => $proposalId, 'result_id' => $outputs->get($index) ?? $outputs->first(), 'impact' => $risk['name_en']]);
            }
        }
    }

    /**
     * Each listed activity's story across the year: drafts through the
     * action, other months written directly; validated months then confirm
     * their statuses (location_activity_statuses) in month order.
     */
    private function fillActivities(MonthlyReport $report): void
    {
        if ($report->activityEntries()->exists()) {
            return;
        }

        $proposalIds = MonthlyReportActivities::proposalsOf($report)->keys()->all();
        $activities = Result::query()->where('type', ResultType::Activity->value)->whereIn('proposal_id', $proposalIds)->orderBy('id')->get();
        $month = CarbonImmutable::parse($report->period)->startOfMonth();

        $entries = [];

        foreach ($activities->values() as $index => $activity) {
            $entry = $this->activityEntry($activity, $index, $month);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        if ($entries === []) {
            return;
        }

        if ($report->status === MonthlyReportStatus::Draft) {
            foreach ($entries as $entry) {
                MonthlyReportActivityEntry::query()->create(['monthly_report_id' => $report->id, 'result_id' => $entry['result_id']]);
            }

            $this->actAs($this->preparerId);
            app(SaveMonthlyReportActivities::class)->handle($report, MonthlyReportStatus::Draft, $entries);

            return;
        }

        foreach ($entries as $entry) {
            $status = ActivityStatus::from($entry['status']);

            MonthlyReportActivityEntry::query()->create([
                'monthly_report_id' => $report->id,
                'result_id' => $entry['result_id'],
                'status' => $status,
                'reason' => in_array($status, [ActivityStatus::NotStarted, ActivityStatus::Suspended, ActivityStatus::Cancelled], true) ? $entry['reason'] : null,
                'started_on' => $status === ActivityStatus::Started ? $entry['started_on'] : null,
                'completed_on' => $status === ActivityStatus::Completed ? $entry['completed_on'] : null,
                'executed_on' => $status === ActivityStatus::Conducted ? $entry['executed_on'] : null,
                'note' => $entry['note'],
            ]);
        }

        if ($report->status === MonthlyReportStatus::Validated) {
            try {
                DB::transaction(fn () => app(MonthlyReportActivityStatuses::class)->confirm($report));
            } catch (ValidationException $exception) {
                $this->command?->warn("Report {$report->id}: activity statuses not confirmed ({$exception->getMessage()}).");
            }
        }
    }

    /**
     * The entry an activity takes in a month, or null once it has stopped.
     * Three continuous stories rotate (steady, completed in August, suspended
     * in July); an event is conducted in June.
     *
     * @return array{result_id: int, status: string, reason: ?string, started_on: ?string, completed_on: ?string, executed_on: ?string, note: ?string}|null
     */
    private function activityEntry(Result $activity, int $index, CarbonImmutable $month): ?array
    {
        $m = $month->month;
        $waiting = 'بانتظار وصول المواد واستكمال تسجيل المشاركين قبل البدء.';

        if (($activity->activity_kind ?? ActivityKind::Continuous) === ActivityKind::Event) {
            $status = match (true) {
                $m < 6 => ActivityStatus::NotStarted,
                $m === 6 => ActivityStatus::Conducted,
                default => null,
            };
        } else {
            $status = match ($index % 3) {
                0 => match (true) {
                    $m < 5 => ActivityStatus::NotStarted,
                    $m === 5 => ActivityStatus::Started,
                    default => ActivityStatus::Ongoing,
                },
                1 => match (true) {
                    $m < 6 => ActivityStatus::NotStarted,
                    $m === 6 => ActivityStatus::Started,
                    $m === 7 => ActivityStatus::Ongoing,
                    $m === 8 => ActivityStatus::Completed,
                    default => null,
                },
                default => match (true) {
                    $m < 5 => ActivityStatus::NotStarted,
                    $m === 5 => ActivityStatus::Started,
                    $m === 7 => ActivityStatus::Suspended,
                    default => ActivityStatus::Ongoing,
                },
            };
        }

        if ($status === null) {
            return null;
        }

        return [
            'result_id' => $activity->id,
            'status' => $status->value,
            'reason' => match ($status) {
                ActivityStatus::NotStarted => $waiting,
                ActivityStatus::Suspended => 'توقف مؤقت بسبب انقطاع الكهرباء في المركز لأسبوعين.',
                default => null,
            },
            'started_on' => $status === ActivityStatus::Started ? $month->addDays(2 + $index)->toDateString() : null,
            'completed_on' => $status === ActivityStatus::Completed ? $month->addDays(20)->toDateString() : null,
            'executed_on' => $status === ActivityStatus::Conducted ? $month->addDays(14)->toDateString() : null,
            'note' => match ($status) {
                ActivityStatus::Ongoing => 'سار النشاط وفق الخطة مع حضور جيد.',
                ActivityStatus::Completed => 'اكتمل النشاط وسُلّمت جميع المخرجات.',
                default => null,
            },
        ];
    }

    /**
     * The "Update risks" line: on for every report that lists risks; risk k
     * happened in month m when (m + k) is a multiple of four.
     */
    private function fillRisks(MonthlyReport $report): void
    {
        if ($report->riskEntries()->exists()) {
            return;
        }

        $listed = MonthlyReportRisks::for($report);

        if ($listed->isEmpty()) {
            return;
        }

        $month = CarbonImmutable::parse($report->period)->month;
        $happened = [];

        foreach ($listed->values() as $index => $row) {
            $happened[$row['risk']->id] = ($month + $index) % 4 === 0;
        }

        if ($report->status === MonthlyReportStatus::Draft) {
            $this->actAs($this->preparerId);
            app(SaveMonthlyReportRisks::class)->handle($report, MonthlyReportStatus::Draft, true, $happened);

            return;
        }

        $report->forceFill(['updates_risks' => true])->save();

        foreach ($happened as $riskId => $didHappen) {
            MonthlyReportRisk::query()->create(['monthly_report_id' => $report->id, 'risk_id' => $riskId, 'happened' => $didHappen]);
        }
    }

    /**
     * Each risk's last answer (risks.happened) is the one of the latest month
     * that answered it, as SaveMonthlyReportRisks leaves it.
     */
    private function syncRiskAnswers(): void
    {
        $latest = MonthlyReportRisk::query()
            ->join('monthly_reports', 'monthly_reports.id', '=', 'monthly_report_risks.monthly_report_id')
            ->orderBy('monthly_reports.period')
            ->get(['monthly_report_risks.risk_id', 'monthly_report_risks.happened'])
            ->keyBy('risk_id');

        foreach ($latest as $riskId => $answer) {
            Risk::query()->whereKey($riskId)->update(['happened' => (bool) $answer->happened]);
        }
    }

    /**
     * Answers to every question the month asks; a draft answers the first
     * two only, through the action.
     */
    private function fillAnswers(MonthlyReport $report): void
    {
        if ($report->answers()->whereNotNull('report_template_question_id')->exists()) {
            return;
        }

        $questions = SaveMonthlyReportAnswers::questions($report)->get();
        $month = CarbonImmutable::parse($report->period)->month;
        $isDraft = $report->status === MonthlyReportStatus::Draft;

        if ($questions->isEmpty()) {
            return;
        }

        $answers = $questions->values()
            ->take($isDraft ? 2 : $questions->count())
            ->map(fn (ReportTemplateQuestion $question): array => ['question_id' => $question->id, 'answer' => $this->answerFor($question, $month + $report->report_template_id)])
            ->all();

        if ($isDraft) {
            $this->actAs($this->preparerId);
            app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, array_values($answers));

            return;
        }

        foreach ($answers as $answer) {
            $question = $questions->firstWhere('id', $answer['question_id']);

            MonthlyReportAnswer::query()->create([
                'monthly_report_id' => $report->id,
                'report_template_question_id' => $question->id,
                'question_text' => $question->text_ar,
                'answer' => $answer['answer'],
            ]);
        }
    }

    private function answerFor(ReportTemplateQuestion $question, int $seed): string
    {
        $pools = [
            1 => [
                'نُفذت جميع الجلسات المخططة وارتفع الحضور مقارنة بالشهر الماضي.',
                'أنهت مجموعة جديدة من المشاركين التدريب وحصلت على شهاداتها.',
                'وُزعت المواد على المستفيدين في موعدها وبالتنسيق مع المجتمع المحلي.',
                'افتُتحت دورة إضافية بعد ارتفاع الطلب من الشباب في المنطقة.',
            ],
            2 => [
                'تأخر وصول بعض المواد، فأعدنا ترتيب الجدول لتعويض الأيام الضائعة.',
                'انقطاع الكهرباء أثّر على الجلسات العملية، واستخدمنا المولد الاحتياطي.',
                'غياب بعض المشاركين بسبب العمل الموسمي، فأضفنا مجموعة مسائية.',
                'لم نواجه تحديات كبيرة هذا الشهر.',
            ],
            3 => [
                'لا تغييرات على الخطة.',
                'نُقلت جلستان إلى الأسبوع التالي بسبب عطلة رسمية.',
                'دُمجت مجموعتان صغيرتان لتحسين استخدام القاعة.',
            ],
            4 => [
                'استكمال الجلسات المتبقية والتحضير لتقييم نهاية الدورة.',
                'بدء التسجيل للمجموعة القادمة وزيارات ميدانية للمتابعة.',
                'تسليم الأدوات للخريجين وتنظيم لقاء مع أصحاب العمل.',
            ],
            5 => [
                'حققنا قرابة ثلثي المستهدف الربعي، والمؤشرات تسير بالاتجاه الصحيح.',
                'تقدم جيد في المخرجات، مع تأخر بسيط في مؤشر التشغيل.',
            ],
            6 => [
                'أطلقت إحدى الخريجات مشروع خياطة منزلي وتعيل اليوم أسرتها.',
                'وجد أحد المتدربين عملاً في ورشة صيانة بعد شهر من التخرج.',
            ],
        ];

        $pool = $pools[$question->narrative_question_id ?? 0] ?? [
            'تواصلنا مع ثلاثة من أصحاب العمل المحليين ووُظّف اثنان من الخريجين.',
            'زار الفريق السوق الأسبوعي مع المتدربين لعرض منتجاتهم.',
            'تُعد قائمة بفرص العمل المتاحة لمشاركتها مع الخريجين الشهر القادم.',
        ];

        return $pool[$seed % count($pool)];
    }

    /**
     * A photo on the report, the evidence each manager line requires, and an
     * attendance sheet on each completed or conducted activity. Drafts go
     * through the action; other months are stored directly the same way.
     */
    private function fillFiles(MonthlyReport $report): void
    {
        if ($this->evidenceTypes->isEmpty() || $report->files()->exists()) {
            return;
        }

        $photoType = ($this->evidenceTypes->get(3) ?? $this->evidenceTypes->first())->id;
        $period = CarbonImmutable::parse($report->period)->format('Y-m');
        $uploads = [['type' => $photoType, 'line' => null, 'entry' => null, 'name' => "activity-photo-{$period}.png"]];

        foreach ($this->requiredEvidence($report) as $lineId => $typeIds) {
            foreach ($typeIds as $typeId) {
                $uploads[] = ['type' => $typeId, 'line' => $lineId, 'entry' => null, 'name' => "evidence-{$lineId}-{$typeId}-{$period}.pdf"];
            }
        }

        $finished = $report->activityEntries()->whereIn('status', [ActivityStatus::Completed->value, ActivityStatus::Conducted->value])->pluck('id');

        foreach ($finished as $entryId) {
            $uploads[] = ['type' => $this->evidenceTypes->first()->id, 'line' => null, 'entry' => (int) $entryId, 'name' => "attendance-{$entryId}-{$period}.pdf"];
        }

        $this->actAs($report->prepared_by ?? $this->preparerId);

        foreach ($uploads as $upload) {
            $file = $this->fakeUpload($upload['name']);

            try {
                if ($report->status === MonthlyReportStatus::Draft) {
                    app(SaveMonthlyReportFile::class)->handle($report, MonthlyReportStatus::Draft, $upload['type'], $file, $upload['line'], $upload['entry']);
                } else {
                    StoredFiles::save(new MonthlyReportFile, $file, 'monthly-report-files/'.$report->id, '', [
                        'monthly_report_id' => $report->id,
                        'monthly_report_line_id' => $upload['line'],
                        'monthly_report_activity_entry_id' => $upload['entry'],
                        'evidence_type_id' => $upload['type'],
                    ], [], 'monthly report file');
                }
            } finally {
                @unlink($file->getRealPath() ?: $file->getPathname());
            }
        }
    }

    /**
     * The evidence types each manager line of the report needs: the union of
     * the types its shares' template lines require (ReadsMonthlyReport's rule).
     *
     * @return array<int, list<int>> type ids keyed by line id
     */
    private function requiredEvidence(MonthlyReport $report): array
    {
        $lines = $report->lines()->with('shares:id,monthly_report_line_id,plan_indicator_id')->get()
            ->reject(fn (MonthlyReportLine $line): bool => $line->entered_by === IndicatorCollector::Meal);

        $required = ReportTemplateLine::query()
            ->where('report_template_id', $report->report_template_id)
            ->whereIn('plan_indicator_id', $lines->flatMap(fn (MonthlyReportLine $line) => $line->shares->pluck('plan_indicator_id'))->unique()->all())
            ->with('evidenceTypes:id')
            ->get()
            ->mapWithKeys(fn (ReportTemplateLine $line): array => [$line->plan_indicator_id => $line->evidenceTypes->modelKeys()]);

        $result = [];

        foreach ($lines as $line) {
            $types = array_values(array_unique($line->shares->flatMap(fn (MonthlyReportLineShare $share): array => $required->get($share->plan_indicator_id, []))->all()));

            if ($types !== []) {
                $result[$line->id] = array_map(intval(...), $types);
            }
        }

        return $result;
    }

    /**
     * A tiny real PDF or PNG in the temp folder, as an upload.
     */
    private function fakeUpload(string $name): UploadedFile
    {
        $isPng = str_ends_with($name, '.png');
        $path = (string) tempnam(sys_get_temp_dir(), 'mrs');

        file_put_contents($path, $isPng
            ? (string) base64_decode(self::PNG)
            : "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 100]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, $name, $isPng ? 'image/png' : 'application/pdf', null, true);
    }

    /**
     * Male / female rows (with persons with disability) on one count
     * indicator per template: its library entry is marked disaggregated and
     * every filled line of it is split so the rows add up to the line (shared
     * programs) or to each share (split programs).
     */
    private function fillBreakdowns(): void
    {
        foreach (ReportTemplate::query()->with('program:id,donor_attribution')->orderBy('id')->get() as $template) {
            $libraryId = MonthlyReportLine::query()
                ->join('monthly_reports', 'monthly_reports.id', '=', 'monthly_report_lines.monthly_report_id')
                ->join('library_indicators', 'library_indicators.id', '=', 'monthly_report_lines.library_indicator_id')
                ->where('monthly_reports.report_template_id', $template->id)
                ->where('library_indicators.measure', IndicatorMeasure::Numeric->value)
                ->orderBy('library_indicators.id')
                ->value('library_indicators.id');

            if ($libraryId === null) {
                continue;
            }

            LibraryIndicator::query()->whereKey($libraryId)->update(['is_disaggregated' => true]);
            $isSplit = $template->program?->donor_attribution === DonorAttribution::Split;

            $lines = MonthlyReportLine::query()
                ->whereIn('monthly_report_id', MonthlyReport::query()->where('report_template_id', $template->id)->select('id'))
                ->where('library_indicator_id', $libraryId)
                ->whereNotNull('value')
                ->whereDoesntHave('breakdowns')
                ->with('shares')
                ->get();

            foreach ($lines as $line) {
                if ($isSplit) {
                    $line->shares->filter(fn (MonthlyReportLineShare $share): bool => $share->value !== null)
                        ->each(fn (MonthlyReportLineShare $share) => $this->splitBySex($line->id, $share->id, (float) $share->value));

                    continue;
                }

                $this->splitBySex($line->id, null, (float) $line->value);
            }
        }
    }

    private function splitBySex(int $lineId, ?int $shareId, float $total): void
    {
        $male = floor($total * mt_rand(40, 60) / 100);
        $parts = [Gender::Male->value => $male, Gender::Female->value => $total - $male];

        foreach ($parts as $gender => $value) {
            MonthlyReportLineBreakdown::query()->create([
                'monthly_report_line_id' => $lineId,
                'monthly_report_line_share_id' => $shareId,
                'gender' => $gender,
                'value' => $value,
                'disabled_value' => round($value * mt_rand(3, 10) / 100),
            ]);
        }
    }

    /**
     * One pending request (through the action), one denied (requested and
     * denied through the actions) and one granted, seeded directly as a
     * past reopen that was corrected and validated again. Each sits on a
     * validated report of a different template when there are enough.
     */
    private function fillReopenRequests(): void
    {
        $validated = MonthlyReport::query()
            ->where('status', MonthlyReportStatus::Validated->value)
            ->orderBy('report_template_id')
            ->orderBy('period')
            ->get()
            ->groupBy('report_template_id')
            ->values();

        if ($validated->isEmpty()) {
            return;
        }

        $pick = fn (int $group, int $fromEnd): ?MonthlyReport => ($reports = $validated->get($group % $validated->count()))?->get(max(0, $reports->count() - $fromEnd));

        $this->requestReopen($pick(0, 1), 'تبيّن أن عدد المستفيدين في السطر الأول ناقص بسبب قائمة حضور وصلت متأخرة.', null);
        $this->requestReopen($pick(1, 2), 'نرغب في تعديل ملاحظة النشاط لتوضيح سبب التأخير.', 'الأرقام مطابقة لقوائم الحضور، والملاحظة تُضاف في تقرير الشهر التالي.');

        $granted = $pick(2, 4);

        if ($granted !== null && $granted->reopenRequests()->doesntExist()) {
            $validatedAt = CarbonImmutable::parse($granted->validated_at ?? $granted->period);

            MonthlyReportReopenRequest::query()->create([
                'monthly_report_id' => $granted->id,
                'requested_by' => $granted->prepared_by ?? $this->preparerId,
                'reason' => 'أُدخل رقم الإناث في خانة الذكور، ونحتاج إلى تصحيحه.',
                'status' => ReopenRequestStatus::Granted,
                'decided_by' => $this->deciderId,
                'decided_at' => $validatedAt->subDays(2),
                'decision_note' => null,
                'created_at' => $validatedAt->subDays(3),
                'updated_at' => $validatedAt->subDays(2),
            ]);
        }
    }

    private function requestReopen(?MonthlyReport $report, string $reason, ?string $denial): void
    {
        if ($report === null || $report->reopenRequests()->exists()) {
            return;
        }

        $this->actAs($report->prepared_by ?? $this->preparerId);
        $request = app(RequestMonthlyReportReopen::class)->handle($report, MonthlyReportStatus::Validated, $reason);

        if ($denial === null) {
            return;
        }

        $this->actAs($this->deciderId);
        app(DecideMonthlyReportReopen::class)->handle($report, $request->id, MonthlyReportStatus::Validated, false, $denial);
    }
}
