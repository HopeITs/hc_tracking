<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Reports;

use App\Actions\MonthlyReports\OpenMonthlyReport;
use App\Models\HrCenter;
use App\Models\HrCity;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Support\MonthlyReportGenerator;
use App\Support\MonthlyReportPreparers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * "Record report" on the Reports page (user, 2026-12-04): choose a program,
 * a month and one of the report templates the user fills there, then land on
 * that month's monthly report to fill it. OpenMonthlyReport authorizes the
 * template, creates the month's draft when it is missing and refuses a month
 * outside the template's window; its refusal shows under the month.
 *
 * The templates offered are those the user prepares or is a filler of
 * (MonthlyReportPreparers::templateIdsFor), the same list as "My reports" on
 * the Monthly Reports page.
 *
 * @property-read Collection<int, ReportTemplate> $fillableTemplates  #[Computed] fillableTemplates()
 * @property-read array<int, string> $fillProgramOptions  #[Computed] fillProgramOptions()
 * @property-read array<string, string> $fillMonthOptions  #[Computed] fillMonthOptions()
 * @property-read array<int, string> $fillTemplateOptions  #[Computed] fillTemplateOptions()
 */
trait PicksMonthlyReportToFill
{
    public bool $showFillModal = false;

    public string $fillProgram = '';

    /** The month as Y-m. */
    public string $fillMonth = '';

    public string $fillTemplate = '';

    /**
     * The report templates this user fills, with their proposals.
     *
     * @return Collection<int, ReportTemplate>
     */
    #[Computed]
    public function fillableTemplates(): Collection
    {
        $user = auth()->user();

        if (! $user->can('reports.create')) {
            return collect();
        }

        $templateIds = app(MonthlyReportPreparers::class)->templateIdsFor($user);

        return $templateIds === [] ? collect() : ReportTemplate::query()
            ->whereKey($templateIds)
            ->with('proposals')
            ->get();
    }

    /**
     * The programs of those templates, by name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function fillProgramOptions(): array
    {
        $names = Program::namesById();

        return $this->fillableTemplates
            ->pluck('program_id')
            ->filter()
            ->unique()
            ->mapWithKeys(fn (int $programId): array => [$programId => $names[$programId] ?? '#'.$programId])
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->all();
    }

    /**
     * The months the chosen program's templates can be filled for, newest
     * first: inside the window of their proposals and not after this month.
     *
     * @return array<string, string> Y-m => "December 2026"
     */
    #[Computed]
    public function fillMonthOptions(): array
    {
        $generator = app(MonthlyReportGenerator::class);
        $thisMonth = CarbonImmutable::today()->startOfMonth();
        $months = [];

        foreach ($this->templatesOfFillProgram() as $template) {
            $window = $generator->windowOf($template);

            if ($window === null) {
                continue;
            }

            $last = $window[1]->startOfMonth()->min($thisMonth);

            for ($month = $window[0]->startOfMonth(); $month->lte($last); $month = $month->addMonth()) {
                $months[$month->format('Y-m')] = $month->translatedFormat('F Y');
            }
        }

        krsort($months);

        return $months;
    }

    /**
     * The chosen program's templates, each named by its place and proposals.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function fillTemplateOptions(): array
    {
        $templates = $this->templatesOfFillProgram();
        $cities = HrCity::query()->whereKey($templates->pluck('city_id')->filter()->unique()->all())->get()->keyBy('id');
        $options = [];

        foreach ($templates as $template) {
            $city = $cities->get($template->city_id)->name ?? (string) $template->city_id;
            $place = match (true) {
                $template->city_wide => __('reports.matrix.place_field_work', ['city' => $city]),
                $template->center_id !== null => __('reports.matrix.place_center', ['center' => HrCenter::remembered($template->center_id)->name ?? '#'.$template->center_id, 'city' => $city]),
                default => __('reports.matrix.place_not_set', ['city' => $city]),
            };
            $proposals = $template->proposals->sortBy('name')->pluck('name')->implode(', ');

            $options[$template->id] = $proposals === '' ? $place : $place.' · '.$proposals;
        }

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    public function openFillModal(): void
    {
        $this->resetErrorBag(['fillProgram', 'fillMonth', 'fillTemplate']);
        $programs = array_keys($this->fillProgramOptions);
        $this->fillProgram = count($programs) === 1 ? (string) $programs[0] : '';
        $this->pickFillDefaults();
        $this->showFillModal = true;
    }

    public function closeFillModal(): void
    {
        $this->showFillModal = false;
        $this->reset('fillProgram', 'fillMonth', 'fillTemplate');
        $this->resetErrorBag(['fillProgram', 'fillMonth', 'fillTemplate']);
    }

    public function updatedFillProgram(): void
    {
        unset($this->fillMonthOptions, $this->fillTemplateOptions);
        $this->resetErrorBag(['fillProgram', 'fillMonth', 'fillTemplate']);
        $this->pickFillDefaults();
    }

    /**
     * Prepare the chosen month of the chosen template and go to it.
     */
    public function openReportToFill(OpenMonthlyReport $openMonthlyReport): void
    {
        $this->validate([
            'fillProgram' => ['required'],
            'fillMonth' => ['required', 'date_format:Y-m'],
            'fillTemplate' => ['required'],
        ], [
            'fillProgram.required' => __('reports.fill.choose_program'),
            'fillMonth.required' => __('reports.fill.choose_month'),
            'fillMonth.date_format' => __('reports.fill.choose_month'),
            'fillTemplate.required' => __('reports.fill.choose_template'),
        ]);

        $template = $this->templatesOfFillProgram()->firstWhere('id', (int) $this->fillTemplate);

        if ($template === null) {
            throw ValidationException::withMessages(['fillTemplate' => __('reports.fill.choose_template')]);
        }

        try {
            $report = $openMonthlyReport->handle($template, CarbonImmutable::createFromFormat('!Y-m', $this->fillMonth));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['fillMonth' => collect($exception->errors())->flatten()->first()]);
        }

        $this->redirectRoute('monthly-reports.show', $report, navigate: true);
    }

    /**
     * @return Collection<int, ReportTemplate>
     */
    private function templatesOfFillProgram(): Collection
    {
        return $this->fillProgram === ''
            ? collect()
            : $this->fillableTemplates->where('program_id', (int) $this->fillProgram)->values();
    }

    /**
     * The newest month and, when the program has a single template, that template.
     */
    private function pickFillDefaults(): void
    {
        $months = array_keys($this->fillMonthOptions);
        $templates = array_keys($this->fillTemplateOptions);

        $this->fillMonth = in_array($this->fillMonth, $months, true) ? $this->fillMonth : (string) ($months[0] ?? '');
        $this->fillTemplate = count($templates) === 1 ? (string) $templates[0] : '';
    }
}
