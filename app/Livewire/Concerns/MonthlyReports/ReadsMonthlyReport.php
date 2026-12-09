<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\MonthlyReports;

use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Enums\ActivityKind;
use App\Enums\ActivityStatus;
use App\Enums\DonorAttribution;
use App\Enums\ExtraFieldType;
use App\Enums\IndicatorCollector;
use App\Enums\IndicatorMeasure;
use App\Enums\MonthlyReportEntryKind;
use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Enums\QuestionResponder;
use App\Enums\ReopenRequestStatus;
use App\Models\EvidenceType;
use App\Models\HrEmployee;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportActivityEntry;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportBeneficiary;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\MonthlyReportReopenRequest;
use App\Models\Proposal;
use App\Support\MealCoverage;
use App\Support\MonthlyReportActivities;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportPeriods;
use App\Support\MonthlyReportSharedTargets;
use App\Support\MonthlyReportSupportingFiles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The read side of monthly-reports/show (T17B): the report with every line,
 * share, breakdown and reopen request in a fixed number of queries, the
 * grid rows shaped in PHP, the abilities the page renders by, and the one
 * helper that forgets all of it after a write.
 *
 * Figures and totals are the ones the server stored (SaveMonthlyReportLines
 * computes them); the page never computes achievement or percentages.
 *
 * @property-read MonthlyReport $report  #[Computed] report()
 * @property-read MonthlyReportPeriods $periods  #[Computed] periods()
 * @property-read DonorAttribution $attribution  #[Computed] attribution()
 * @property-read array{update: bool, fillMealLines: bool, submit: bool, validate: bool, approveAsOfficer: bool, return: bool, returnToOfficer: bool, requestReopen: bool, markSeen: bool, markSeenAsProgramManager: bool, addNote: bool, delete: bool} $abilities  #[Computed] abilities()
 * @property-read MonthlyReportReopenRequest|null $decidableRequest  #[Computed] decidableRequest()
 * @property-read string|null $submitBlocker  #[Computed] submitBlocker()
 * @property-read list<array<string, mixed>> $rows  #[Computed] rows()
 * @property-read list<array{id: int, code: string, name: string}> $incompleteLines  #[Computed] incompleteLines()
 * @property-read int $pendingMealLines  #[Computed] pendingMealLines()
 * @property-read array{kinds: list<array{id: int, name: string, required: bool, instruction: string|null, done: bool, missing: bool, files: list<array{id: int, name: string, type: string, url: string}>}>, others: list<array{id: int, name: string, type: string, url: string}>, hasFile: bool, missing: list<string>, needed: int} $supportingFiles  #[Computed] supportingFiles()
 * @property-read Collection<int, EvidenceType> $evidenceTypes  #[Computed] evidenceTypes()
 * @property-read list<array<string, mixed>> $activities  #[Computed] activities()
 * @property-read list<array{id: string, key: string|null, text: string, proposal: string|null, quarter_end: bool, responder: QuestionResponder, answer: string|null, editable: bool}> $narrativeBlocks  #[Computed] narrativeBlocks()
 * @property-read Collection<int, MonthlyReportAnswer> $answeredQuestions  #[Computed] answeredQuestions()
 * @property-read array{done: int, total: int, percent: int, needed: list<string>}|null $progress  #[Computed] progress()
 * @property-read list<array{key: string, label: string, type: ExtraFieldType|null, options: list<string>, required: bool, quarter_end: bool, proposal: string|null, value: string|null, editable: bool}> $fieldBlocks  #[Computed] fieldBlocks() (EditsMonthlyReportFields)
 */
trait ReadsMonthlyReport
{
    /**
     * The activity statuses Submit wants evidence for (SubmitMonthlyReport::ensureEvidence()).
     *
     * @var list<ActivityStatus>
     */
    private const array EvidencedStatuses = [ActivityStatus::Completed, ActivityStatus::Conducted];

    #[Locked]
    public int $monthlyReportId;

    /**
     * The status the page rendered, sent back as every action's
     * `expectedStatus`; refreshed only from the server.
     */
    #[Locked]
    public string $renderedStatus = '';

    #[Computed]
    public function report(): MonthlyReport
    {
        $report = MonthlyReport::query()
            ->with([
                'template',
                'template.program:id,donor_attribution',
                'lines' => fn (Relation $query) => $query->orderBy('id'),
                'lines.libraryIndicator',
                'lines.shares' => fn (Relation $query) => $query->orderBy('id'),
                'lines.shares.planIndicator:id,indicator_id,target,period,source_type,source_id',
                'lines.shares.planIndicator.source',
                'lines.breakdowns',
                'files' => fn (Relation $query) => $query->orderBy('id'),
                'files.evidenceType:id,name_ar,name_en',
                'answers',
                'activityEntries',
                'reopenRequests' => fn (Relation $query) => $query->latest('id'),
                'reopenRequests.requester:id,hr_user_id',
                'reopenRequests.decider:id,hr_user_id',
                'preparer:id,hr_user_id',
                'submitter:id,hr_user_id',
                'validator:id,hr_user_id',
                'returner:id,hr_user_id',
            ])
            ->findOrFail($this->monthlyReportId);

        $proposals = $report->lines
            ->flatMap(fn (MonthlyReportLine $line) => $line->shares)
            ->map(fn (MonthlyReportLineShare $share) => $share->planIndicator->source)
            ->filter(fn (mixed $source): bool => $source instanceof Proposal)
            ->unique('id');

        (new Collection($proposals->all()))->load('donor:id,name');

        return $report;
    }

    #[Computed]
    public function periods(): MonthlyReportPeriods
    {
        return MonthlyReportPeriods::for($this->report->template);
    }

    #[Computed]
    public function attribution(): DonorAttribution
    {
        return MonthlyReportLineBuilder::attributionOf($this->report->template);
    }

    /**
     * What the viewer may do on this report, by MonthlyReportPolicy.
     *
     * @return array{update: bool, fillMealLines: bool, submit: bool, validate: bool, approveAsOfficer: bool, return: bool, returnToOfficer: bool, requestReopen: bool, markSeen: bool, markSeenAsProgramManager: bool, addNote: bool, delete: bool}
     */
    #[Computed]
    public function abilities(): array
    {
        $user = auth()->user();
        $report = $this->report;

        return [
            'update' => $user->can('update', $report),
            'fillMealLines' => $user->can('fillMealLines', $report),
            'submit' => $user->can('submit', $report),
            'validate' => $user->can('validate', $report),
            'approveAsOfficer' => $user->can('approveAsOfficer', $report),
            'return' => $user->can('return', $report),
            'returnToOfficer' => $user->can('returnToOfficer', $report),
            'requestReopen' => $user->can('requestReopen', $report),
            'markSeen' => $user->can('markSeen', $report),
            'markSeenAsProgramManager' => $user->can('markSeenAsProgramManager', $report),
            'addNote' => $user->can('addNote', $report),
            'delete' => $user->can('delete', $report),
        ];
    }

    /**
     * The pending reopen request the viewer may decide, if any.
     */
    #[Computed]
    public function decidableRequest(): ?MonthlyReportReopenRequest
    {
        $pending = $this->report->reopenRequests->firstWhere('status', ReopenRequestStatus::Pending);

        return $pending !== null && auth()->user()->can('decideReopen', [$this->report, $pending]) ? $pending : null;
    }

    /**
     * Why Submit is not available yet, or null.
     */
    #[Computed]
    public function submitBlocker(): ?string
    {
        if ($this->report->status !== MonthlyReportStatus::Draft) {
            return null;
        }

        if (MealCoverage::officerForPlace($this->report->template->place()) === null) {
            return __('monthly_reports.approval.no_officer');
        }

        return $this->periods->canSubmit($this->report);
    }

    /**
     * The grid rows, sorted by indicator code, everything the grid shows.
     *
     * @return list<array{
     *     id: int,
     *     code: string,
     *     name: string,
     *     secondary_name: ?string,
     *     frequency_note: ?string,
     *     kind: MonthlyReportEntryKind,
     *     unit: string,
     *     meal: bool,
     *     editable: bool,
     *     disaggregated: bool,
     *     split: bool,
     *     numerator_label: string,
     *     denominator_label: string,
     *     fixed_denominator: ?int,
     *     target: string,
     *     computed: string,
     *     note: ?string,
     *     filled: bool,
     *     shares: list<array{id: int, donor: ?string, proposal: ?Proposal, target: string, fixed_denominator: ?int, computed: string, filled: bool}>,
     *     shared: array{centers: int, target: string, reached: ?string}|null,
     *     files: list<array{id: int, name: string, type: string, url: string}>,
     * }>
     */
    #[Computed]
    public function rows(): array
    {
        $report = $this->report;
        $split = $this->attribution === DonorAttribution::Split;
        $abilities = $this->abilities;
        // D-90: a target the centers of its row share; each center enters its own figure, the page only reads what they reached together.
        $sharedTargets = app(MonthlyReportSharedTargets::class)->for($report);
        $rows = [];

        foreach ($report->lines as $line) {
            $library = $line->libraryIndicator;
            $kind = MonthlyReportEntryKind::for($library);
            $meal = $line->entered_by === IndicatorCollector::Meal;
            $unit = $library->measure === IndicatorMeasure::Percentage ? '%' : '';
            $arabic = app()->getLocale() === 'ar';
            $other = $arabic ? $library->name_en : $library->name_ar;
            $targets = array_values($line->shares->map(fn (MonthlyReportLineShare $share): float => (float) $share->planIndicator->target)->all());
            $period = $line->shares->first()?->planIndicator->period;
            $sharedTarget = $line->shares->map(fn (MonthlyReportLineShare $share): ?array => $sharedTargets[$share->plan_indicator_id] ?? null)->filter()->first();

            $shares = [];

            foreach ($line->shares as $share) {
                $source = $share->planIndicator->source;
                $proposal = $source instanceof Proposal ? $source : null;

                $shares[] = [
                    'id' => $share->id,
                    'donor' => $proposal?->donor?->name,
                    'proposal' => $proposal,
                    'target' => self::figure((float) $share->planIndicator->target).$unit,
                    'fixed_denominator' => $share->fixed_denominator,
                    'computed' => self::computed($share->value, $share->not_measured, $unit),
                    'filled' => $kind->isFilled($share->value, $share->numerator, $share->not_measured),
                ];
            }

            $rows[] = [
                'id' => $line->id,
                'code' => $library->code,
                'name' => $library->localizedName(),
                'secondary_name' => filled($other) && $other !== $library->localizedName() ? $other : null,
                'frequency_note' => $library->frequency_note,
                'kind' => $kind,
                'unit' => $unit,
                'meal' => $meal,
                'editable' => $meal
                    ? $report->status === MonthlyReportStatus::Submitted && $abilities['fillMealLines']
                    : $report->status === MonthlyReportStatus::Draft && $abilities['update'],
                'disaggregated' => $library->is_disaggregated,
                'split' => $split && count($shares) > 0,
                'numerator_label' => filled($library->numerator_label) ? $library->numerator_label : ($kind === MonthlyReportEntryKind::FixedRatio ? __('monthly_reports.count') : __('monthly_reports.numerator')),
                'denominator_label' => filled($library->denominator_label) ? $library->denominator_label : __('monthly_reports.denominator'),
                'fixed_denominator' => $line->fixed_denominator,
                'target' => $targets === [] ? '—' : self::figure($this->attribution->combine($targets)).$unit.($period === null ? '' : ' · '.$period->label()),
                'computed' => self::computed($line->value, $line->not_measured, $unit),
                'note' => $line->note,
                'filled' => $split && $shares !== []
                    ? collect($shares)->every(fn (array $share): bool => $share['filled'])
                    : $kind->isFilled($line->value, $line->numerator, $line->not_measured),
                'shares' => $shares,
                'files' => $this->fileRows($line->id, null),
                'shared' => $sharedTarget === null ? null : [
                    'centers' => $sharedTarget['centers'],
                    'target' => self::figure($sharedTarget['target']).$unit,
                    'reached' => $sharedTarget['reached'] === null ? null : self::figure($sharedTarget['reached']).$unit,
                ],
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['code'], $a['id']] <=> [$b['code'], $b['id']]);

        return $rows;
    }

    /**
     * Manager lines still empty: what Submit would refuse.
     *
     * @return list<array{id: int, code: string, name: string}>
     */
    #[Computed]
    public function incompleteLines(): array
    {
        return array_values(array_map(
            fn (array $row): array => ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name']],
            array_filter($this->rows, fn (array $row): bool => ! $row['meal'] && ! $row['filled']),
        ));
    }

    /**
     * MEAL lines not filled yet: what Validate waits for (D-48a).
     */
    #[Computed]
    public function pendingMealLines(): int
    {
        return count(array_filter($this->rows, fn (array $row): bool => $row['meal'] && ! $row['filled']));
    }

    /**
     * The supporting files of the whole report (Task 2.4): each kind the
     * template asks for (required or optional, with the MEAL Manager's note)
     * with the files attached for it, the other report
     * files, and what is still needed. The same rule SubmitMonthlyReport
     * enforces (MonthlyReportSupportingFiles); `needed` counts the missing
     * kinds, or 1 when the report has no supporting file at all.
     *
     * @return array{kinds: list<array{id: int, name: string, required: bool, instruction: string|null, done: bool, missing: bool, files: list<array{id: int, name: string, type: string, url: string}>}>, others: list<array{id: int, name: string, type: string, url: string}>, hasFile: bool, missing: list<string>, needed: int}
     */
    #[Computed]
    public function supportingFiles(): array
    {
        $report = $this->report;
        $status = MonthlyReportSupportingFiles::status($report, $report->files);
        $reportFiles = $report->files->filter(fn (MonthlyReportFile $file): bool => $file->monthly_report_line_id === null && $file->monthly_report_activity_entry_id === null);
        $missingIds = $status['missing']->map(fn (EvidenceType $type): int => $type->id)->all();
        $askedIds = $status['asked']->map(fn (EvidenceType $type): int => $type->id)->all();

        return [
            'kinds' => array_values($status['asked']->map(fn (EvidenceType $type): array => [
                'id' => $type->id,
                'name' => $type->localizedName(),
                'required' => $status['settings'][$type->id]['is_required'] ?? true,
                'instruction' => $status['settings'][$type->id]['instruction'] ?? null,
                'done' => ! in_array($type->id, $missingIds, true) && $reportFiles->contains('evidence_type_id', $type->id),
                'missing' => in_array($type->id, $missingIds, true),
                'files' => $this->reportFileRows($reportFiles->where('evidence_type_id', $type->id)),
            ])->all()),
            'others' => $this->reportFileRows($reportFiles->reject(fn (MonthlyReportFile $file): bool => in_array($file->evidence_type_id, $askedIds, true))),
            'hasFile' => $status['hasFile'],
            'missing' => array_values($status['missing']->map(fn (EvidenceType $type): string => $type->localizedName())->all()),
            'needed' => $status['missing']->isNotEmpty() ? $status['missing']->count() : ($status['hasFile'] ? 0 : 1),
        ];
    }

    /**
     * The active evidence types, for the upload dialog.
     *
     * @return Collection<int, EvidenceType>
     */
    #[Computed]
    public function evidenceTypes(): Collection
    {
        return EvidenceType::query()->active()->ordered()->get(['id', 'name_ar', 'name_en']);
    }

    /**
     * The activities this month (contracts §13, D-49b, D-51), shaped for the
     * page: the statuses the activity's kind allows, its planned weeks, its
     * carry-over badge, its saved entry and that entry's files.
     *
     * @return list<array{id: int, statement: string, proposal: ?string, statuses: list<ActivityStatus>, entry_id: ?int, status: ?ActivityStatus, reason: ?string, started_on: ?string, completed_on: ?string, executed_on: ?string, note: ?string, planned: ?string, carried: ?string, late: bool, files: list<array{id: int, name: string, type: string, url: string}>, needs_evidence: bool}>
     */
    #[Computed]
    public function activities(): array
    {
        $entries = $this->report->activityEntries->keyBy('result_id');
        $rows = [];

        foreach (MonthlyReportActivities::for($this->report) as $row) {
            $activity = $row['activity'];
            $entry = $entries->get($activity->id);
            $carried = $row['carried_from']?->translatedFormat('F Y');
            $files = $entry === null ? [] : $this->fileRows(null, $entry->id);

            $rows[] = [
                'id' => $activity->id,
                'statement' => $activity->statement,
                'proposal' => $row['proposal_name'],
                'statuses' => ActivityStatus::allowedFor($activity->activity_kind ?? ActivityKind::Continuous),
                'entry_id' => $entry?->id,
                'status' => $entry?->status,
                'reason' => $entry?->reason,
                'started_on' => self::dateText($entry?->started_on),
                'completed_on' => self::dateText($entry?->completed_on),
                'executed_on' => self::dateText($entry?->executed_on),
                'note' => $entry?->note,
                'planned' => match (true) {
                    ! $row['scheduled'] => null,
                    $row['planned_weeks'] === null || $row['planned_weeks'] === [] => (string) __('monthly_reports.planned_this_month'),
                    default => trans_choice('monthly_reports.planned_weeks', count($row['planned_weeks']), ['weeks' => self::weeks($row['planned_weeks'])]),
                },
                'carried' => $carried === null ? null : (string) __($row['late'] ? 'monthly_reports.late_from' : 'monthly_reports.continuing_from', ['month' => $carried]),
                'late' => $row['late'],
                'files' => $files,
                'needs_evidence' => $entry !== null && in_array($entry->status, self::EvidencedStatuses, true) && $files === [],
            ];
        }

        return $rows;
    }

    /**
     * The narrative blocks of the month, one per answer (contracts §13.1
     * item 3). A draft asks the template's live questions, a quarter-end
     * one once per proposal whose quarter ends this month (Q14). A submitted
     * or validated report lists the answers it kept with the question text
     * stored at answer time (D-41), plus, while submitted, the MEAL questions
     * nobody answered yet. A block is editable by the preparer for a center
     * question in a draft, and by the validator for a MEAL question while
     * submitted; `key` is the `answers.{key}` input (null for an answer
     * whose question was removed).
     *
     * @return list<array{id: string, key: string|null, text: string, proposal: string|null, quarter_end: bool, responder: QuestionResponder, answer: string|null, editable: bool}>
     */
    #[Computed]
    public function narrativeBlocks(): array
    {
        $report = $this->report;
        $abilities = $this->abilities;
        $stored = $report->answers->filter(fn (MonthlyReportAnswer $answer): bool => $answer->report_template_question_id !== null)
            ->keyBy(fn (MonthlyReportAnswer $answer): string => SaveMonthlyReportAnswers::slotKey($answer->report_template_question_id, $answer->proposal_id));
        $blocks = [];

        if ($report->status === MonthlyReportStatus::Draft) {
            foreach (SaveMonthlyReportAnswers::slots($report) as $slot) {
                $question = $slot['question'];
                $blocks[] = [
                    'id' => $slot['key'],
                    'key' => $slot['key'],
                    'text' => $question->localizedText(),
                    'proposal' => $slot['proposal']?->name,
                    'quarter_end' => $question->frequency === NarrativeQuestionFrequency::QuarterEnd,
                    'responder' => $question->answered_by,
                    'answer' => $stored->get($slot['key'])?->answer,
                    'editable' => $question->answered_by === QuestionResponder::Center && $abilities['update'],
                ];
            }

            return $blocks;
        }

        $mealWritable = $report->status === MonthlyReportStatus::Submitted && $abilities['fillMealLines'];

        foreach ($this->answeredQuestions as $answer) {
            $responder = $answer->question->answered_by ?? QuestionResponder::Center;
            $key = $answer->report_template_question_id === null ? null : SaveMonthlyReportAnswers::slotKey($answer->report_template_question_id, $answer->proposal_id);
            $blocks[] = [
                'id' => 'stored-'.$answer->id,
                'key' => $key,
                'text' => $answer->question_text,
                'proposal' => $answer->proposal?->name,
                'quarter_end' => $answer->proposal_id !== null || $answer->question?->frequency === NarrativeQuestionFrequency::QuarterEnd,
                'responder' => $responder,
                'answer' => $answer->answer,
                'editable' => $mealWritable && $key !== null && $responder === QuestionResponder::Meal,
            ];
        }

        if ($report->status === MonthlyReportStatus::Submitted) {
            foreach (SaveMonthlyReportAnswers::slots($report) as $slot) {
                $question = $slot['question'];

                if ($question->answered_by !== QuestionResponder::Meal || $stored->has($slot['key'])) {
                    continue;
                }

                $blocks[] = [
                    'id' => $slot['key'],
                    'key' => $slot['key'],
                    'text' => $question->localizedText(),
                    'proposal' => $slot['proposal']?->name,
                    'quarter_end' => $question->frequency === NarrativeQuestionFrequency::QuarterEnd,
                    'responder' => QuestionResponder::Meal,
                    'answer' => null,
                    'editable' => $mealWritable,
                ];
            }
        }

        return $blocks;
    }

    /**
     * Who writes the MEAL section: the governorate MEAL officer of the
     * report's place, by name; null when there is none (the MEAL Manager is
     * not named instead: without an officer the report cannot be sent).
     */
    #[Computed]
    public function mealOfficerName(): ?string
    {
        $employeeId = MealCoverage::officerForPlace($this->report->template->place());

        return $employeeId === null ? null : HrEmployee::query()->find($employeeId)?->name;
    }

    /**
     * The answers a submitted or validated report keeps, with the question
     * text stored at answer time (D-41): a later change to the template never
     * shows here. Ordered by the linked question's current frequency and
     * position, answers whose question was removed last, then by id. Empty
     * on a draft.
     *
     * @return Collection<int, MonthlyReportAnswer>
     */
    #[Computed]
    public function answeredQuestions(): Collection
    {
        $report = $this->report;

        if ($report->status === MonthlyReportStatus::Draft) {
            return new Collection;
        }

        $report->answers->loadMissing(['question:id,frequency,answered_by,sort_order', 'proposal:id,name']);

        return $report->answers
            ->sort(fn (MonthlyReportAnswer $left, MonthlyReportAnswer $right): int => self::answerOrder($left) <=> self::answerOrder($right))
            ->values();
    }

    /**
     * How far the viewer's part of the month is filled, and what is still
     * needed. On a draft it counts exactly what SubmitMonthlyReport refuses
     * without, nothing optional: the preparer's lines, the beneficiaries rows,
     * the required extra fields, the supporting files (one per required kind,
     * or one at all) and a file on every completed or conducted activity.
     * Activity statuses and answers are optional, so they are not counted.
     * The month and MEAL officer checks are the Send blocker's, not progress.
     * The validator's MEAL lines while
     * submitted. Null when the viewer has nothing to fill. Counts only; the
     * beneficiaries rows come from EditsMonthlyReportBeneficiaries and the
     * fields from EditsMonthlyReportFields, which the page also uses.
     *
     * @return array{done: int, total: int, percent: int, needed: list<string>}|null
     */
    #[Computed]
    public function progress(): ?array
    {
        $report = $this->report;
        $rows = $this->rows;

        if ($report->status === MonthlyReportStatus::Submitted && $this->abilities['fillMealLines']) {
            $mealRows = array_filter($rows, fn (array $row): bool => $row['meal']);
            $filled = count(array_filter($mealRows, fn (array $row): bool => $row['filled']));
            $pending = count($mealRows) - $filled;
            // Only the MEAL slots approving waits for (SaveMonthlyReportAnswers::unansweredMealSlots): a stored answer to a question switched off since is shown, not owed.
            $mealSlotKeys = SaveMonthlyReportAnswers::slots($report)->pluck('key')->all();
            $mealBlocks = array_filter($this->narrativeBlocks, fn (array $block): bool => $block['responder'] === QuestionResponder::Meal && in_array($block['key'], $mealSlotKeys, true));
            $mealWritten = count(array_filter($mealBlocks, fn (array $block): bool => filled($block['answer'])));
            $needed = $pending > 0 ? [trans_choice('monthly_reports.needed_meal_lines', $pending, ['count' => $pending])] : [];

            if ($mealWritten < count($mealBlocks)) {
                $needed[] = (string) __('monthly_reports.meal_section_required');
            }

            return self::progressOf($filled + $mealWritten, count($mealRows) + count($mealBlocks), $needed);
        }

        if (! $this->fillsNarrative()) {
            return null;
        }

        $managerRows = array_filter($rows, fn (array $row): bool => ! $row['meal']);
        $filledRows = count(array_filter($managerRows, fn (array $row): bool => $row['filled']));
        $supporting = $this->supportingFiles;
        $missingFiles = $supporting['needed'];
        $requiredKinds = count(array_filter($supporting['kinds'], fn (array $kind): bool => $kind['required']));
        $fileSlots = max(1, $requiredKinds);
        $finishedEntries = $report->activityEntries->filter(fn (MonthlyReportActivityEntry $entry): bool => in_array($entry->status, self::EvidencedStatuses, true));
        $evidenced = $finishedEntries->filter(fn (MonthlyReportActivityEntry $entry): bool => $report->files->contains('monthly_report_activity_entry_id', $entry->id))->count();
        $withoutEvidence = $finishedEntries->count() - $evidenced;
        $savedBeneficiaryRows = $report->beneficiaries()->get(['kind', 'age_group'])
            ->map(fn (MonthlyReportBeneficiary $row): string => $row->kind->value.'|'.$row->age_group)->all();
        $beneficiaryRows = $this->beneficiaryRows();
        $emptyBeneficiaryRows = count(array_filter($beneficiaryRows, fn (array $row): bool => ! in_array($row['kind']->value.'|'.$row['age_group'], $savedBeneficiaryRows, true)));
        $requiredFields = array_filter($this->fieldBlocks, fn (array $block): bool => $block['required']);
        $blankFields = count(array_filter($requiredFields, fn (array $block): bool => blank($block['value'])));

        $emptyRows = count($managerRows) - $filledRows;
        $needed = [];

        if ($emptyRows > 0) {
            $needed[] = trans_choice('monthly_reports.needed_indicators', $emptyRows, ['count' => $emptyRows]);
        }

        if ($emptyBeneficiaryRows > 0) {
            $needed[] = trans_choice('monthly_reports.needed_beneficiaries', $emptyBeneficiaryRows, ['count' => $emptyBeneficiaryRows]);
        }

        if ($blankFields > 0) {
            $needed[] = trans_choice('monthly_reports.needed_fields', $blankFields, ['count' => $blankFields]);
        }

        if ($missingFiles > 0) {
            $needed[] = trans_choice('monthly_reports.needed_files', $missingFiles, ['count' => $missingFiles]);
        }

        if ($withoutEvidence > 0) {
            $needed[] = trans_choice('monthly_reports.needed_activity_evidence', $withoutEvidence, ['count' => $withoutEvidence]);
        }

        return self::progressOf(
            $filledRows + (count($beneficiaryRows) - $emptyBeneficiaryRows) + (count($requiredFields) - $blankFields) + ($fileSlots - $missingFiles) + $evidenced,
            count($managerRows) + count($beneficiaryRows) + count($requiredFields) + $fileSlots + $finishedEntries->count(),
            $needed,
        );
    }

    /**
     * @param  list<string>  $needed
     * @return array{done: int, total: int, percent: int, needed: list<string>}
     */
    protected static function progressOf(int $done, int $total, array $needed): array
    {
        return [
            'done' => $done,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) floor($done * 100 / $total),
            'needed' => $needed,
        ];
    }

    /**
     * Whether the viewer fills activities and answers: the preparer side on
     * a draft only.
     */
    protected function fillsNarrative(): bool
    {
        return $this->report->status === MonthlyReportStatus::Draft && $this->abilities['update'];
    }

    /**
     * The files of one line or one activity entry, as the page lists them.
     *
     * @return list<array{id: int, name: string, type: string, url: string}>
     */
    protected function fileRows(?int $lineId, ?int $entryId): array
    {
        $report = $this->report;

        return array_values($report->files
            ->filter(fn (MonthlyReportFile $file): bool => $lineId !== null
                ? $file->monthly_report_line_id === $lineId
                : $file->monthly_report_activity_entry_id === $entryId)
            ->map(fn (MonthlyReportFile $file): array => [
                'id' => $file->id,
                'name' => $file->original_name ?? basename($file->path),
                'type' => $file->evidenceType->localizedName(),
                'url' => route('monthly-reports.files.download', [$report, $file->id]),
            ])
            ->all());
    }

    /**
     * Report files as the page lists them.
     *
     * @param  iterable<MonthlyReportFile>  $files
     * @return list<array{id: int, name: string, type: string, url: string}>
     */
    protected function reportFileRows(iterable $files): array
    {
        $rows = [];

        foreach ($files as $file) {
            $rows[] = [
                'id' => $file->id,
                'name' => $file->original_name ?? basename($file->path),
                'type' => $file->evidenceType->localizedName(),
                'url' => route('monthly-reports.files.download', [$this->report, $file->id]),
            ];
        }

        return $rows;
    }

    /**
     * Forget every computed read so the page re-renders from the server.
     * Runs after every write and after a stale or refused one.
     */
    protected function forgetMonthlyReport(): void
    {
        unset(
            $this->report, $this->periods, $this->attribution, $this->abilities, $this->decidableRequest,
            $this->submitBlocker, $this->rows, $this->incompleteLines, $this->pendingMealLines,
            $this->supportingFiles, $this->evidenceTypes, $this->activities, $this->narrativeBlocks, $this->mealOfficerName, $this->answeredQuestions, $this->progress,
        );

        $this->renderedStatus = $this->report->status->value;
    }

    protected function renderedStatus(): MonthlyReportStatus
    {
        return MonthlyReportStatus::from($this->renderedStatus);
    }

    /**
     * The sort key of a stored answer: removed question last, then the
     * question's frequency and position, then the answer's id.
     *
     * @return array{int, string, int, int}
     */
    protected static function answerOrder(MonthlyReportAnswer $answer): array
    {
        $question = $answer->question;

        return [$question === null ? 1 : 0, $question?->frequency->value ?? '', $question->sort_order ?? 0, $answer->id];
    }

    /**
     * "2", "2 and 3", "1, 2 and 4".
     *
     * @param  list<int>  $weeks
     */
    protected static function weeks(array $weeks): string
    {
        sort($weeks);
        $last = array_pop($weeks);

        return $weeks === [] ? (string) $last : implode(', ', $weeks).__('monthly_reports.weeks_and').$last;
    }

    protected static function dateText(mixed $date): ?string
    {
        return $date === null ? null : CarbonImmutable::parse($date)->toDateString();
    }

    /**
     * A stored figure as the page shows it: no trailing ".00".
     */
    protected static function figure(float $value): string
    {
        return number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
    }

    /**
     * The value the server computed, as text: a dash when empty, the Not
     * measured label when so marked.
     */
    protected static function computed(mixed $value, bool $notMeasured, string $unit): string
    {
        return match (true) {
            $notMeasured => __('monthly_reports.not_measured'),
            $value === null => '—',
            default => self::figure((float) $value).$unit,
        };
    }
}
