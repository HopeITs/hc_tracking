<?php

use App\Livewire\Concerns\ReportTemplates\EditsTemplateSections;
use App\Livewire\Concerns\RespondsToPlaceAssignments;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateFillers;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateLines;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateQuestions;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateSettings;
use App\Livewire\Concerns\ReportTemplates\ManagesTemplateTalk;
use App\Livewire\Concerns\ReportTemplates\ShowsTemplateTabs;
use App\Models\HrEmployee;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Support\MealCoverage;
use App\Support\MonthlyReportNames;
use App\Support\Reporting\TemplateDirectory;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| A report template's own page, Build tab (Task 1.4): the template is found by
| its place from the route, never through a project. Header facts, the lines
| (edit, retire, confirm) and the narrative questions. Only the MEAL Manager
| edits; everyone else who may see it reads. The talk and fillers sections
| (Task 1.6) and the beneficiaries, extra fields and files sections (Task
| 2.7) sit around the questions.
*/
new #[Layout('layouts::desk'), Title('titles.report_template')] class extends Component {
    use EditsTemplateSections;
    use ManagesTemplateFillers;
    use ManagesTemplateLines;
    use ManagesTemplateQuestions;
    use ManagesTemplateSettings;
    use ManagesTemplateTalk;
    use ShowsTemplateTabs;
    use RespondsToPlaceAssignments;

    /**
     * The template's proposals: their place at this template waits on its responsible.
     *
     * @return list<int>
     */
    protected function placeAssignmentProposalIds(): array
    {
        return array_values(array_map(intval(...), $this->reportTemplate->proposals()->pluck('proposals.id')->all()));
    }

    protected function placeAssignmentAnswered(): void
    {
        unset($this->templateConfirmBlockers, $this->reportTemplateItems);
    }

    #[Locked]
    public int $reportTemplateId;

    public function mount(ReportTemplate $reportTemplate): void
    {
        Gate::authorize('view', $reportTemplate);

        $this->reportTemplateId = $reportTemplate->id;
    }

    #[Computed]
    public function placeTitle(): string
    {
        return app(MonthlyReportNames::class)->place($this->reportTemplate);
    }

    /**
     * The facts the header states: place, program and its manager, who fills
     * the report and which MEAL officer answers for the place.
     *
     * @return array{governorate: string|null, program: string|null, programManager: string|null, location: string|null, fillers: list<string>, mealOfficer: string|null}
     */
    #[Computed]
    public function templateFacts(): array
    {
        $template = $this->reportTemplate;
        $parts = app(MonthlyReportNames::class)->placeParts($template);
        $managerId = Program::query()->whereKey($template->program_id)->value('manager_id');
        $officerId = MealCoverage::officerForPlace($template->place());

        return [
            'governorate' => $parts['city'],
            'program' => $parts['program'],
            'programManager' => $managerId === null ? null : HrEmployee::query()->find((int) $managerId)?->name,
            'location' => $template->city_wide ? (string) __('report_templates.show.field_work') : $parts['center'],
            'fillers' => TemplateDirectory::fillersOf($template)->map(fn ($user): string => $user->name)->values()->all(),
            'mealOfficer' => $officerId === null ? null : HrEmployee::query()->find($officerId)?->name,
        ];
    }
};
?>

@php
    $template = $this->reportTemplate;
    $templateItems = $this->reportTemplateItems;
    $canManageTemplate = $this->canManageReportTemplate;
    $selectedCount = count($selectedTemplateLineIds);
@endphp

<div class="flex flex-col gap-4" data-report-template-show>
    @include('pages.report-templates._show-header')
    @include('partials.place-assignment-ask')
    @php
        $activeTab = $this->activeTemplateTab();
    @endphp
    @include('pages.report-templates._show-tabs')
    @if ($activeTab === 'build')
        @include('pages.report-templates._show-talk')
        @include('pages.report-templates._show-details')
        @include('pages.report-templates._show-fillers')
        @include('pages.report-templates._show-lines')
        @include('pages.report-templates._show-beneficiaries')
        @include('pages.report-templates._show-questions')
        @include('pages.report-templates._show-fields')
        @include('pages.report-templates._show-files')
    @elseif ($activeTab === 'preview')
        @include('pages.report-templates._show-preview')
    @elseif ($activeTab === 'calendar')
        @include('pages.report-templates._show-calendar')
    @else
        @include('pages.report-templates._show-history')
    @endif
    @includeWhen($canManageTemplate, 'pages.report-templates._show-modals')
</div>
