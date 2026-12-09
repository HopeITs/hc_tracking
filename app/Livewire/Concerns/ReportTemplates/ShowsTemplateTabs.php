<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\ReportTemplates;

use App\Enums\BeneficiaryKind;
use App\Enums\NarrativeQuestionFrequency;
use App\Enums\ReportTemplateLineStatus;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Support\MonthlyReportPeriods;
use App\Support\Reporting\BeneficiaryLayout;
use App\Support\Reporting\QuarterEnds;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The Preview, Calendar and History tabs of a report template's own page
 * (Task 1.7). All three only read: nothing typed on the preview is saved and
 * switching a tab writes nothing. The Build tab is the page's existing
 * content. The month, the calendar year and the tab live in the URL so a
 * link opens the same view.
 *
 * Used by report-templates/show only; the page provides `$reportTemplateId`
 * and the computed `reportTemplate` (ManagesTemplateLines).
 *
 * @property-read ReportTemplate $reportTemplate
 * @property-read array{governorate: string|null, program: string|null, programManager: string|null, location: string|null, fillers: list<string>, mealOfficer: string|null} $templateFacts
 * @property-read array{from: CarbonImmutable, to: CarbonImmutable}|null $templateWindow
 * @property-read CarbonImmutable|null $previewMonthDate
 * @property-read array<string, mixed>|null $monthPreview
 * @property-read array<string, mixed>|null $calendarGrid
 */
trait ShowsTemplateTabs
{
    /** @var list<string> */
    public const array TEMPLATE_TABS = ['build', 'preview', 'calendar', 'history'];

    #[Url(as: 'tab', except: 'build')]
    public string $templateTab = 'build';

    #[Url(as: 'month', except: '')]
    public string $previewMonth = '';

    #[Url(as: 'year', except: '')]
    public string $calendarYear = '';

    public function setTemplateTab(string $tab): void
    {
        $this->templateTab = in_array($tab, self::TEMPLATE_TABS, true) ? $tab : 'build';
    }

    public function setCalendarYear(string $year): void
    {
        $this->calendarYear = $year;
    }

    /**
     * The tab shown: an unknown name in the URL means Build.
     */
    public function activeTemplateTab(): string
    {
        return in_array($this->templateTab, self::TEMPLATE_TABS, true) ? $this->templateTab : 'build';
    }

    /**
     * From the earliest proposal start to the latest proposal end (the
     * extended end when one is set); null while the template has no proposal.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}|null
     */
    #[Computed]
    public function templateWindow(): ?array
    {
        $proposals = $this->reportTemplate->proposals()->get();

        if ($proposals->isEmpty()) {
            return null;
        }

        $from = $proposals->map(fn (Proposal $proposal): CarbonImmutable => QuarterEnds::startOf($proposal))->min();
        $to = $proposals->map(fn (Proposal $proposal): CarbonImmutable => CarbonImmutable::parse(($proposal->extended_date_end ?? $proposal->actual_date_end ?? $proposal->planned_date_end)->toDateString())->startOfMonth())->max();

        return ['from' => $from, 'to' => $to->lessThan($from) ? $from : $to];
    }

    /**
     * The month the preview shows: the one in the URL when it lies in the
     * window, else the current month moved into the window.
     */
    #[Computed]
    public function previewMonthDate(): ?CarbonImmutable
    {
        $window = $this->templateWindow;

        if ($window === null) {
            return null;
        }

        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->previewMonth) === 1
            ? CarbonImmutable::parse($this->previewMonth.'-01')
            : CarbonImmutable::now()->startOfMonth();

        return $month->lessThan($window['from']) ? $window['from'] : ($month->greaterThan($window['to']) ? $window['to'] : $month);
    }

    /**
     * The window's months for the preview's select, oldest first.
     *
     * @return list<array{key: string, label: string}>
     */
    #[Computed]
    public function previewMonthOptions(): array
    {
        $window = $this->templateWindow;
        $options = [];

        for ($month = $window['from'] ?? null; $month !== null && $month->lessThanOrEqualTo($window['to']); $month = $month->addMonth()) {
            $options[] = ['key' => $month->format('Y-m'), 'label' => $month->translatedFormat('F Y')];
        }

        return $options;
    }

    /**
     * What the center would see for the month, read only.
     *
     * @return array{month: CarbonImmutable, due: CarbonImmutable, lines: list<array{id: int, name: string}>, pending: list<array{id: int, name: string}>, monthly: list<string>, beneficiaries: list<array{kind: BeneficiaryKind, age_group: string|null, index: int}>, fields: list<ReportTemplateField>, files: list<array{name: string, required: bool, instruction: string|null}>, quarters: list<array{proposal: Proposal, number: int, start: string, questions: list<string>, fields: list<ReportTemplateField>}>}|null
     */
    #[Computed]
    public function monthPreview(): ?array
    {
        $month = $this->previewMonthDate;

        if ($month === null) {
            return null;
        }

        $template = $this->reportTemplate;
        $lines = $this->loadedLines();
        $questions = $this->activeQuestions();
        $quarterQuestions = $this->questionTexts($questions, NarrativeQuestionFrequency::QuarterEnd);
        $fields = $template->fields()->current()->get();
        $quarterFields = array_values($fields->where('frequency', NarrativeQuestionFrequency::QuarterEnd)->all());
        $asksAtQuarterEnd = $quarterQuestions !== [] || $quarterFields !== [];

        return [
            'month' => $month,
            'due' => MonthlyReportPeriods::for($template)->dueDate($month),
            'lines' => array_values($lines->filter(fn (ReportTemplateLine $line): bool => $line->isDueIn($month))->map(fn (ReportTemplateLine $line): array => $this->lineSummary($line))->all()),
            'pending' => array_values($lines->filter(fn (ReportTemplateLine $line): bool => $this->wouldBeDueIn($line, $month, ReportTemplateLineStatus::Pending))->map(fn (ReportTemplateLine $line): array => $this->lineSummary($line))->all()),
            'monthly' => $this->questionTexts($questions, NarrativeQuestionFrequency::Monthly),
            'beneficiaries' => BeneficiaryLayout::rows(BeneficiaryLayout::forTemplate($template)),
            'fields' => array_values($fields->where('frequency', NarrativeQuestionFrequency::Monthly)->all()),
            'files' => (function () use ($template): array {
                $settings = $template->fileKindSettings();

                return array_values($template->requiredFileTypes()->active()->ordered()->get()->map(fn ($type): array => [
                    'name' => $type->localizedName(),
                    'required' => $settings[$type->id]['is_required'] ?? true,
                    'instruction' => $settings[$type->id]['instruction'] ?? null,
                ])->all());
            })(),
            'quarters' => ! $asksAtQuarterEnd ? [] : array_values(QuarterEnds::proposalsEndingIn($template, $month)->map(function (Proposal $proposal) use ($month, $quarterQuestions, $quarterFields): array {
                $start = QuarterEnds::startOf($proposal);

                return [
                    'proposal' => $proposal,
                    'number' => intdiv(($month->year - $start->year) * 12 + ($month->month - $start->month), 3) + 1,
                    'start' => $start->translatedFormat('M Y'),
                    'questions' => $quarterQuestions,
                    'fields' => $quarterFields,
                ];
            })->all()),
        ];
    }

    /**
     * The year the calendar shows: the one chosen when the window covers it,
     * else the current year moved into the window.
     */
    public function calendarYearShown(): int
    {
        $window = $this->templateWindow;

        if ($window === null) {
            return CarbonImmutable::now()->year;
        }

        $year = ctype_digit($this->calendarYear) ? (int) $this->calendarYear : CarbonImmutable::now()->year;

        return max($window['from']->year, min($window['to']->year, $year));
    }

    /**
     * The 12-month grid of the year shown: a row per line, one for the
     * monthly questions, one for the beneficiaries table with the supporting
     * files (every month), one for the monthly extra fields when there are
     * any, and one per proposal for its quarter-end questions and fields
     * (only when the template asks any at quarter end). A cell is `due`, `pending`, `retired` or null (or `question` / `quarter`
     * on those rows); months outside the template window are `outside`.
     *
     * @return array{year: int, years: list<int>, months: list<array{key: string, label: string, current: bool, inside: bool}>, lines: list<array{id: int, name: string, status: ReportTemplateLineStatus, cells: array<string, string|null>}>, monthly: array<string, string|null>|null, beneficiaries: array<string, string|null>, fields: array<string, string|null>|null, quarters: list<array{proposal: Proposal, cells: array<string, string|null>}>}|null
     */
    #[Computed]
    public function calendarGrid(): ?array
    {
        $window = $this->templateWindow;

        if ($window === null) {
            return null;
        }

        $year = $this->calendarYearShown();
        $now = CarbonImmutable::now()->startOfMonth();
        $months = [];

        for ($number = 1; $number <= 12; $number++) {
            $month = CarbonImmutable::createFromDate($year, $number, 1)->startOfDay();
            $months[] = [
                'key' => $month->format('Y-m'),
                'label' => $month->translatedFormat('M'),
                'current' => $month->equalTo($now),
                'inside' => $month->greaterThanOrEqualTo($window['from']) && $month->lessThanOrEqualTo($window['to']),
            ];
        }

        $inside = array_column($months, 'inside', 'key');
        $activeQuestions = $this->activeQuestions();
        $asksAtQuarterEnd = $activeQuestions->contains(fn (ReportTemplateQuestion $question): bool => $question->frequency === NarrativeQuestionFrequency::QuarterEnd)
            || $this->reportTemplate->fields()->current()->where('frequency', NarrativeQuestionFrequency::QuarterEnd->value)->exists();
        $proposals = $asksAtQuarterEnd ? $this->reportTemplate->proposals()->orderBy('proposals.id')->get() : new Collection;

        $lines = array_values($this->loadedLines()->map(function (ReportTemplateLine $line) use ($months, $inside): array {
            $cells = [];

            foreach ($months as $entry) {
                $month = CarbonImmutable::parse($entry['key'].'-01');
                $cells[$entry['key']] = $inside[$entry['key']] ? match ($line->status) {
                    ReportTemplateLineStatus::Confirmed => $line->isDueIn($month) ? 'due' : null,
                    ReportTemplateLineStatus::Pending => $this->wouldBeDueIn($line, $month, ReportTemplateLineStatus::Pending) ? 'pending' : null,
                    ReportTemplateLineStatus::Retired => $this->wouldBeDueIn($line, $month, ReportTemplateLineStatus::Retired) ? 'retired' : null,
                } : null;
            }

            return [...$this->lineSummary($line), 'status' => $line->status, 'cells' => $cells];
        })->all());

        $hasMonthly = $activeQuestions->contains(fn (ReportTemplateQuestion $question): bool => $question->frequency === NarrativeQuestionFrequency::Monthly);

        $hasMonthlyFields = $this->reportTemplate->fields()->current()->where('frequency', NarrativeQuestionFrequency::Monthly->value)->exists();

        return [
            'year' => $year,
            'years' => range($window['from']->year, $window['to']->year),
            'months' => $months,
            'lines' => $lines,
            'monthly' => $hasMonthly ? array_map(fn (bool $isInside): ?string => $isInside ? 'question' : null, $inside) : null,
            'beneficiaries' => array_map(fn (bool $isInside): ?string => $isInside ? 'table' : null, $inside),
            'fields' => $hasMonthlyFields ? array_map(fn (bool $isInside): ?string => $isInside ? 'field' : null, $inside) : null,
            'quarters' => array_values($proposals->map(fn (Proposal $proposal): array => [
                'proposal' => $proposal,
                'cells' => collect($months)->mapWithKeys(fn (array $entry): array => [
                    $entry['key'] => $entry['inside'] && QuarterEnds::endsIn($proposal, CarbonImmutable::parse($entry['key'].'-01')) ? 'quarter' : null,
                ])->all(),
            ])->all()),
        ];
    }

    /**
     * The template's lines with what the name needs, oldest first.
     *
     * @return Collection<int, ReportTemplateLine>
     */
    private function loadedLines(): Collection
    {
        return $this->reportTemplate->lines()
            ->with(['planIndicator:id,indicator_id', 'planIndicator.indicator:id,name,code,library_indicator_id', 'planIndicator.indicator.libraryIndicator:id,code,name_ar,name_en,frequency,follow_up_months'])
            ->orderBy('id')
            ->get();
    }

    /**
     * The questions the center is asked: the active ones, in order.
     *
     * @return Collection<int, ReportTemplateQuestion>
     */
    private function activeQuestions(): Collection
    {
        return $this->reportTemplate->questions()->active()->ordered()->get();
    }

    /**
     * @param  Collection<int, ReportTemplateQuestion>  $questions
     * @return list<string>
     */
    private function questionTexts(Collection $questions, NarrativeQuestionFrequency $frequency): array
    {
        return array_values($questions->where('frequency', $frequency)->map(fn (ReportTemplateQuestion $question): string => $question->localizedText())->all());
    }

    /**
     * @return array{id: int, name: string}
     */
    private function lineSummary(ReportTemplateLine $line): array
    {
        $indicator = $line->planIndicator?->indicator;

        return ['id' => $line->id, 'name' => $indicator?->libraryIndicator?->localizedName() ?? (string) $indicator?->name];
    }

    /**
     * Whether the line's schedule would ask for the month if it were in the
     * given state: a pending line once confirmed, a retired line in the
     * months before it stopped. Reads the schedule only; a line in another
     * state is never due here.
     */
    private function wouldBeDueIn(ReportTemplateLine $line, CarbonImmutable $month, ReportTemplateLineStatus $state): bool
    {
        if ($line->status !== $state) {
            return false;
        }

        $asConfirmed = clone $line;
        $asConfirmed->status = ReportTemplateLineStatus::Confirmed;

        return $asConfirmed->isDueIn($month);
    }
}
