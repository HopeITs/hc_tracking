<?php

use App\Actions\ReportTemplates\CreateReportTemplateForProposal;
use App\Actions\ReportTemplates\JoinReportTemplate;
use App\Actions\ReportTemplates\StartReportTemplate;
use App\Actions\Targets\SaveProposalTargetsGrid;
use App\Enums\IndicatorMeasure;
use App\Enums\Period;
use App\Enums\ProposalStatus;
use App\Models\Indicator;
use App\Models\PlanIndicator;
use App\Models\ProgramTemplate;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\ReportTemplate;
use App\Support\MonthlyReportNames;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use App\Support\ReportTemplatePrefiller;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The New report template wizard (Report Template Builder, Task 1.5), MEAL
| Manager only. Four steps: proposal, place, new or existing, indicators with
| the program template to start from. A free place starts a template
| (StartReportTemplate); an occupied place is joined or made separate, which
| decides the waiting placement (JoinReportTemplate,
| CreateReportTemplateForProposal). The URL carries the proposal and the place
| (ReportPlace::key()), so a waiting placement opens the wizard at step 3,
| and a free place skips step 3 (it has one answer) straight to step 4.
| Step 4 lists the proposal's logframe indicators of the place's program: the
| ones with a target at the place, and the others with a target box filled
| from the logframe. Saving creates those targets on the place's location row
| (SaveProposalTargetsGrid, which links an indicator to the library first) in
| the same transaction as the template.
| Nothing from the page is trusted: every action re-reads the proposal, the
| place and the template from the database and the actions authorize again.
*/
new #[Layout('layouts::desk'), Title('report_template_wizard.title')] class extends Component
{
    #[Url(as: 'proposal', except: '')]
    public string $proposalId = '';

    #[Url(as: 'place', except: '')]
    public string $placeKey = '';

    public int $step = 1;

    /** 'new' (a free place), 'create' (a separate report) or the id of the report to join. */
    public string $way = '';

    /** The program template to start from; '' starts from none. */
    public string $programTemplateId = '';

    /** @var list<int|string> */
    public array $selectedPlacementTargets = [];

    /** @var list<int|string> logframe indicators ticked that have no target at the place yet */
    public array $selectedIndicators = [];

    /** @var array<int|string, string> indicator id => the target typed for the place */
    public array $newTargets = [];

    /**
     * The version (SaveProposalTargetsGrid::versionOf()) of the target an
     * offered indicator already has on the place's row, as step 4 read it;
     * absent when it has none. Saving sends it, so that target is kept and
     * linked to the library, and one changed meanwhile is refused as stale.
     *
     * @var array<int|string, string>
     */
    public array $newTargetVersions = [];

    public function mount(): void
    {
        $this->authorizeBuild();

        if ($this->proposal === null) {
            $this->proposalId = '';
            $this->placeKey = '';
        } elseif ($this->placeEntry === null || ! $this->placeEntry['selectable']) {
            $this->placeKey = $this->onlyPlaceKey();
            $this->step = 2;
        } elseif ($this->placeIsFree) {
            $this->way = 'new';
            $this->openIndicators();
        } else {
            $this->step = 3;
        }
    }

    /** Whether the chosen place has no report yet, so step 3 has one answer and is skipped. */
    #[Computed]
    public function placeIsFree(): bool
    {
        return ($this->placeEntry['state'] ?? null) === 'free';
    }

    /**
     * The donor-approved proposals that have a place to report at.
     *
     * @return Collection<int, Proposal>
     */
    #[Computed]
    public function proposalOptions(): Collection
    {
        return Proposal::query()
            ->whereIn('status', array_map(fn (ProposalStatus $status): string => $status->value, ProposalStatus::approvedByDonor()))
            ->whereHas('locations', fn ($query) => $query->whereNotNull('program_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'internal_project_number']);
    }

    #[Computed]
    public function proposal(): ?Proposal
    {
        return $this->proposalOptions->contains('id', (int) $this->proposalId) ? Proposal::query()->find((int) $this->proposalId) : null;
    }

    /**
     * Every place of the proposal with what can be done there: `free` starts
     * a template, `occupied` (with its placement waiting) joins or separates,
     * the others cannot be chosen. The templates at every place come from one
     * query, each place keeping those exactly at it (as ReportTemplate::atPlace()).
     *
     * @return list<array{key: string, place: ReportPlace, label: string, state: string, selectable: bool, templateId: int|null}>
     */
    #[Computed]
    public function places(): array
    {
        if ($this->proposal === null) {
            return [];
        }

        $names = app(MonthlyReportNames::class);
        $entries = [];
        $places = collect(app(PlaceBridge::class)->placesOfProposal($this->proposal));
        $setPlaces = $places->reject(fn (ReportPlace $place): bool => $place->isUnset());
        $candidates = $setPlaces->isEmpty() ? collect() : ReportTemplate::query()
            ->whereIn('city_id', $setPlaces->map(fn (ReportPlace $place): int => $place->cityId)->unique()->values()->all())
            ->whereIn('program_id', $setPlaces->map(fn (ReportPlace $place): int => $place->programId)->unique()->values()->all())
            ->with('proposals:id')
            ->get();

        foreach ($places as $place) {
            $at = $place->isUnset() ? collect() : $candidates->filter(function (ReportTemplate $template) use ($place): bool {
                $at = $template->place();

                return $at->cityId === $place->cityId && $at->programId === $place->programId && $at->cityWide === $place->cityWide && $at->centerId === $place->centerId;
            })->values();
            $own = $at->first(fn (ReportTemplate $template): bool => $template->proposals->contains('id', $this->proposal->id));

            $state = match (true) {
                $place->isUnset() => 'unset',
                $own !== null => 'done',
                $at->isEmpty() => 'free',
                default => 'occupied',
            };

            $entries[$place->key()] = [
                'key' => $place->key(),
                'place' => $place,
                'label' => $names->place((new ReportTemplate)->forceFill(['city_id' => $place->cityId, 'program_id' => $place->programId, 'center_id' => $place->centerId, 'city_wide' => $place->cityWide])),
                'state' => $state,
                'selectable' => in_array($state, ['free', 'occupied'], true),
                'templateId' => $own?->id,
            ];
        }

        return array_values($entries);
    }

    /**
     * The place the URL or step 2 names, when it is one of the proposal's.
     *
     * @return array{key: string, place: ReportPlace, label: string, state: string, selectable: bool, templateId: int|null}|null
     */
    #[Computed]
    public function placeEntry(): ?array
    {
        return collect($this->places)->firstWhere('key', $this->placeKey);
    }

    /**
     * The reports at the place that other proposals fill, to join.
     *
     * @return Collection<int, ReportTemplate>
     */
    #[Computed]
    public function joinableTemplates(): Collection
    {
        if ($this->proposal === null || $this->placeEntry === null || $this->placeEntry['state'] !== 'occupied') {
            return new Collection;
        }

        return ReportTemplate::query()->atPlace($this->placeEntry['place'])
            ->whereHas('proposals', fn ($query) => $query->whereKeyNot($this->proposal->id))
            ->with('proposals:id,name')
            ->withCount(['lines as confirmed_count' => fn ($query) => $query->where('status', 'confirmed')])
            ->orderBy('id')->get();
    }

    /** Whether the way chosen in step 3 is adding to an existing report. */
    #[Computed]
    public function isJoining(): bool
    {
        return ctype_digit($this->way);
    }

    /**
     * The proposal's targets at the place; a joined report's own indicators are
     * marked shared (always added).
     *
     * @return list<array{id: int, indicatorId: int, name: string, shared: bool, libraryId: int|null}>
     */
    #[Computed]
    public function targets(): array
    {
        if ($this->proposal === null || $this->placeEntry === null || ! $this->placeEntry['selectable']) {
            return [];
        }

        $planned = app(ReportTemplatePrefiller::class)->plannedLines($this->proposal, $this->placeEntry['place'])['lines'];
        $joined = $this->isJoining ? $this->joinableTemplates->firstWhere('id', (int) $this->way) : null;
        $sharedLibraries = $joined === null ? [] : $joined->lines()->where('status', '!=', 'retired')
            ->join('plan_indicators as p', 'p.id', '=', 'report_template_lines.plan_indicator_id')
            ->join('indicators as i', 'i.id', '=', 'p.indicator_id')->pluck('i.library_indicator_id')->all();

        return PlanIndicator::query()->whereKey(array_keys($planned))
            ->where('source_type', 'proposal')->where('source_id', $this->proposal->id)
            ->with('indicator')->orderBy('id')->get()
            ->map(fn (PlanIndicator $target): array => [
                'id' => $target->id,
                'indicatorId' => $target->indicator_id,
                'name' => (string) $target->indicator->name,
                'shared' => in_array($target->indicator->library_indicator_id, $sharedLibraries, true),
                'libraryId' => $target->indicator->library_indicator_id,
            ])->all();
    }

    /**
     * The proposal's logframe indicators of the place's program that step 4
     * does not list as targets (those carry a library link): ticking one
     * creates its target on save. The box starts from the logframe's own
     * target when the proposal has one location for the program (or the
     * indicator is a percentage), else empty. An indicator that already has a
     * target on the place's row (one never linked to the library) starts from
     * that target and carries its version, so saving keeps that target and
     * links the indicator instead of adding a second one.
     *
     * @return list<array{id: int, name: string, libraryId: int|null, percent: bool, prefill: string, version: string|null}>
     */
    #[Computed]
    public function newIndicators(): array
    {
        if ($this->proposal === null || $this->placeEntry === null || ! $this->placeEntry['selectable'] || $this->locationForPlace === null) {
            return [];
        }

        $programId = $this->placeEntry['place']->programId;
        $taken = array_column($this->targets, 'indicatorId');
        $single = $this->proposal->locations()->where('program_id', $programId)->count() === 1;
        $indicators = Indicator::query()
            ->whereIn('result_id', Result::query()->proposalFramework($this->proposal->id)
                ->where(fn ($query) => $query->whereNull('program_id')->orWhere('program_id', $programId))->select('id'))
            ->whereNotIn('id', $taken)
            ->orderBy('result_id')->orderBy('id')
            ->get(['id', 'name', 'library_indicator_id', 'measure', 'target']);
        $existing = PlanIndicator::query()
            ->where('source_type', SaveProposalTargetsGrid::SourceType)->where('source_id', $this->proposal->id)
            ->where('proposal_location_id', $this->locationForPlace->id)
            ->whereIn('indicator_id', $indicators->modelKeys())
            ->get(['id', 'indicator_id', 'target', 'updated_at'])
            ->keyBy('indicator_id');
        $figure = fn (mixed $value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return array_values($indicators->map(function (Indicator $indicator) use ($single, $existing, $figure): array {
            $percent = $indicator->measure === IndicatorMeasure::Percentage;
            $target = $existing->get($indicator->id);

            return [
                'id' => $indicator->id,
                'name' => (string) $indicator->name,
                'libraryId' => $indicator->library_indicator_id,
                'percent' => $percent,
                'prefill' => match (true) {
                    $target !== null => $target->target === null ? '' : $figure($target->target),
                    $indicator->target !== null && ($single || $percent) => $figure($indicator->target),
                    default => '',
                },
                'version' => $target === null ? null : SaveProposalTargetsGrid::versionOf($target),
            ];
        })->all());
    }

    /**
     * The proposal's location row whose targets report at the place: its
     * own place equals it, or it is shared by several centres, one of them
     * the place's (D-90).
     */
    #[Computed]
    public function locationForPlace(): ?ProposalLocation
    {
        if ($this->proposal === null || $this->placeEntry === null) {
            return null;
        }

        $place = $this->placeEntry['place'];

        return $this->proposal->locations()->where('city_id', $place->cityId)->where('program_id', $place->programId)
            ->with('centers')->orderBy('sort')->orderBy('id')->get()
            ->first(function (ProposalLocation $row) use ($place): bool {
                $columns = PlanIndicator::placeColumnsForRow($row);

                return $columns['all_centers']
                    ? ! $place->cityWide && in_array($place->centerId, $row->centerIds(), true)
                    : $columns['city_wide'] === $place->cityWide && $columns['center_id'] === $place->centerId;
            });
    }

    /**
     * The program templates of the place's program, first by id first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ProgramTemplate>
     */
    #[Computed]
    public function programTemplates(): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->placeEntry === null) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return ProgramTemplate::query()->where('program_id', $this->placeEntry['place']->programId)
            ->withCount(['indicators', 'questions'])->orderBy('id')->get();
    }

    /** Step 1 to 2: the proposal must be one of the listed ones. */
    public function chooseProposal(): void
    {
        $this->authorizeBuild();
        $this->resetValidation();
        $this->forget();

        if ($this->proposal === null) {
            $this->addError('proposalId', __('report_template_wizard.proposal.invalid'));

            return;
        }

        $this->placeKey = $this->onlyPlaceKey();
        $this->step = 2;
    }

    /** The key of the proposal's place when it is the only one that can be chosen, so step 2 opens with it ticked. */
    private function onlyPlaceKey(): string
    {
        $selectable = collect($this->places)->where('selectable', true);

        return $selectable->count() === 1 ? $selectable->first()['key'] : '';
    }

    /** Step 2 to 3: the place must be one of the proposal's that can be chosen. */
    public function choosePlace(): void
    {
        $this->authorizeBuild();
        $this->resetValidation();
        $this->forget();

        if ($this->proposal === null) {
            $this->step = 1;

            return;
        }

        if ($this->placeEntry === null || ! $this->placeEntry['selectable']) {
            $this->addError('placeKey', __('report_template_wizard.place.invalid'));

            return;
        }

        if ($this->placeIsFree) {
            $this->way = 'new';
            $this->openIndicators();

            return;
        }

        $this->way = '';
        $this->step = 3;
    }

    /** Step 3 to 4: a free place starts new; an occupied one joins a report or makes a separate one. */
    public function chooseWay(): void
    {
        $this->authorizeBuild();
        $this->resetValidation();
        $this->forget();

        $entry = $this->placeEntry;

        if ($this->proposal === null || $entry === null || ! $entry['selectable']) {
            $this->step = $this->proposal === null ? 1 : 2;

            return;
        }

        $valid = $entry['state'] === 'free'
            ? $this->way === 'new'
            : ($this->way === 'create' || ($this->isJoining && $this->joinableTemplates->contains('id', (int) $this->way)));

        if (! $valid) {
            $this->addError('way', __('report_template_wizard.way.invalid'));

            return;
        }

        $this->openIndicators();
    }

    /** Step 4 opens with "Start from" set and the indicators ticked from it. */
    private function openIndicators(): void
    {
        $this->programTemplateId = $this->isJoining ? '' : (string) ($this->programTemplates->first()?->id ?? '');
        $this->selectedPlacementTargets = $this->defaultTargets();
        $this->selectedIndicators = $this->defaultIndicators();
        $this->newTargets = array_column($this->newIndicators, 'prefill', 'id');
        $this->newTargetVersions = array_filter(array_column($this->newIndicators, 'version', 'id'), fn (?string $version): bool => $version !== null);
        $this->step = 4;
    }

    /** "Start from" changed: tick what the program template chose, or every indicator with none. */
    public function updatedProgramTemplateId(): void
    {
        $this->forget();
        $this->selectedPlacementTargets = $this->defaultTargets();
        $this->selectedIndicators = $this->defaultIndicators();
    }

    /** Step 4 "Tick all": every indicator listed, the shared ones included. */
    public function tickAllIndicators(): void
    {
        $this->selectedPlacementTargets = array_column($this->targets, 'id');
        $this->selectedIndicators = array_column($this->newIndicators, 'id');
    }

    /** Step 4 "None": only the shared indicators stay, since a joined report always adds them. */
    public function tickNoIndicators(): void
    {
        $this->selectedPlacementTargets = array_column(array_filter($this->targets, fn (array $target): bool => $target['shared']), 'id');
        $this->selectedIndicators = [];
    }

    /** Back to an earlier step; never forward, the steps validate on the way. A free place skips step 3 going back too. */
    public function goToStep(int $step): void
    {
        $this->authorizeBuild();

        if ($step === 3 && $this->placeIsFree) {
            $step = 2;
        }

        if ($step >= 1 && $step < $this->step) {
            $this->resetValidation();
            $this->step = $step;
        }
    }

    public function save(): void
    {
        $this->authorizeBuild();
        $this->forget();

        $proposal = $this->proposal ?? abort(404);
        $entry = $this->placeEntry;

        if ($entry === null || ! $entry['selectable']) {
            throw ValidationException::withMessages(['placement' => __('report_templates.placement_wrong_place')]);
        }

        $from = null;
        if (! $this->isJoining && $this->programTemplateId !== '') {
            $from = $this->programTemplates->firstWhere('id', (int) $this->programTemplateId)
                ?? throw ValidationException::withMessages(['programTemplateId' => __('report_template_wizard.indicators.program_template_invalid')]);
        }

        $template = DB::transaction(function () use ($proposal, $entry, $from): ReportTemplate {
            $ids = [...array_values(array_map(intval(...), $this->selectedPlacementTargets)), ...$this->createTickedTargets($proposal)];

            if ($entry['state'] === 'free') {
                abort_unless($this->way === 'new', 422);

                return app(StartReportTemplate::class)->handle($proposal, $entry['place'], $from, $ids);
            }

            if ($this->way === 'create') {
                return app(CreateReportTemplateForProposal::class)->handle($proposal, $entry['place'], 'pending', $from, $ids);
            }

            $joined = $this->joinableTemplates->firstWhere('id', (int) $this->way) ?? abort(404);

            return app(JoinReportTemplate::class)->handle($proposal, $joined, $ids);
        });

        Flux::toast(variant: 'success', text: __('report_template_wizard.saved'));
        $this->redirectRoute('report-templates.show', $template, navigate: true);
    }

    /**
     * Create the targets of the ticked logframe indicators on the place's
     * location row, with the typed numbers and each indicator's frequency.
     * Runs inside save()'s transaction, so a refused template keeps none.
     *
     * @return list<int> the new plan_indicator ids
     */
    private function createTickedTargets(Proposal $proposal): array
    {
        $offered = collect($this->newIndicators)->keyBy('id');
        $ticked = array_values(array_filter(array_map(intval(...), $this->selectedIndicators), fn (int $id): bool => $offered->has($id)));
        $row = $this->locationForPlace;

        if ($ticked === [] || $row === null) {
            return [];
        }

        $errors = [];

        foreach ($ticked as $id) {
            if (! is_numeric(trim((string) ($this->newTargets[$id] ?? '')))) {
                $errors['newTargets.'.$id] = __('report_template_wizard.indicators.target_required');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $frequencies = Indicator::query()->whereKey($ticked)->get(['id', 'frequency'])->keyBy('id');
        $cells = array_map(fn (int $id): array => [
            'indicator_id' => $id,
            'location_id' => $row->id,
            'value' => trim((string) $this->newTargets[$id]),
            'period' => $frequencies->get($id)?->frequency?->value ?? Period::Monthly->value,
            'target_population' => null,
            'version' => isset($this->newTargetVersions[$id]) ? (string) $this->newTargetVersions[$id] : null,
        ], $ticked);

        try {
            app(SaveProposalTargetsGrid::class)->handle($proposal, $cells);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->wizardTargetErrors($exception, $ticked));
        }

        return array_values(array_map(intval(...), PlanIndicator::query()
            ->where('source_type', SaveProposalTargetsGrid::SourceType)->where('source_id', $proposal->id)
            ->where('proposal_location_id', $row->id)->whereIn('indicator_id', $ticked)->pluck('id')->all()));
    }

    /**
     * The targets grid's refusal in the wizard's words: a cell's message
     * goes under its indicator's target box (a stale one asks to reload this
     * page), the grid's "fix the marked cells" summary becomes the wizard's
     * own, and any other message stays under the step.
     *
     * @param  list<int>  $ticked  the indicator ids, in the order of the cells sent
     * @return array<string, list<string>>
     */
    private function wizardTargetErrors(ValidationException $exception, array $ticked): array
    {
        $errors = [];

        foreach ($exception->errors() as $key => $messages) {
            if (preg_match('/^cells\.(\d+)/', $key, $match) === 1 && isset($ticked[(int) $match[1]])) {
                $errors['newTargets.'.$ticked[(int) $match[1]]] = array_map(fn (string $message): string => $message === __('targets.cell_stale') ? __('report_template_wizard.indicators.target_stale') : $message, $messages);

                continue;
            }

            $errors['placement'] = $key === 'cells' ? [__('report_template_wizard.indicators.targets_refused')] : $messages;
        }

        return $errors;
    }

    /**
     * The logframe indicators ticked when step 4 opens or "Start from"
     * changes: every one with no program template, else those whose library
     * entry the program template chose.
     *
     * @return list<int>
     */
    private function defaultIndicators(): array
    {
        $from = $this->isJoining || $this->programTemplateId === '' ? null : $this->programTemplates->firstWhere('id', (int) $this->programTemplateId);
        $indicators = collect($this->newIndicators);

        if ($from === null) {
            return array_values(array_map(intval(...), $indicators->pluck('id')->all()));
        }

        $chosen = $from->indicators()->pluck('library_indicators.id')->all();

        return array_values(array_map(intval(...), $indicators->filter(fn (array $indicator): bool => in_array($indicator['libraryId'], $chosen, true))->pluck('id')->all()));
    }

    /**
     * What is ticked when step 4 opens or "Start from" changes.
     *
     * @return list<int>
     */
    private function defaultTargets(): array
    {
        $targets = collect($this->targets);
        $from = $this->isJoining || $this->programTemplateId === '' ? null : $this->programTemplates->firstWhere('id', (int) $this->programTemplateId);

        if ($from === null) {
            return $targets->pluck('id')->all();
        }

        $chosen = $from->indicators()->pluck('library_indicators.id')->all();

        return $targets->filter(fn (array $target): bool => in_array($target['libraryId'], $chosen, true))->pluck('id')->all();
    }

    private function authorizeBuild(): void
    {
        Gate::authorize('create', ReportTemplate::class);
    }

    private function forget(): void
    {
        unset($this->proposalOptions, $this->proposal, $this->places, $this->placeEntry, $this->placeIsFree, $this->joinableTemplates, $this->isJoining, $this->targets, $this->newIndicators, $this->locationForPlace, $this->programTemplates);
    }
};
?>

@php
    $steps = ['proposal', 'place', 'way', 'indicators'];
    $saveKey = $this->isJoining ? 'join' : ($this->way === 'create' ? 'create' : 'new');
@endphp

<div class="mx-auto flex w-full max-w-3xl flex-col gap-5 pb-24" data-report-template-wizard data-step="{{ $step }}">
    <x-ui.detail-header
        :back="\App\Support\BackUrl::for(route('report-templates.index'))"
        :breadcrumbs="[['label' => __('titles.report_templates'), 'url' => route('report-templates.index')], ['label' => __('report_template_wizard.title')]]"
        :title="__('report_template_wizard.title')"
    />

    @include('pages.report-templates._create-stepper')

    <x-ui.panel :clip="false" :title="__('report_template_wizard.'.$steps[$step - 1].'.heading')" data-test="wizard-step-{{ $step }}">
        <div class="flex flex-col gap-4 p-4">
            @if ($step === 1)
                @include('pages.report-templates._create-step-proposal')
            @elseif ($step === 2)
                @include('pages.report-templates._create-step-place')
            @elseif ($step === 3)
                @include('pages.report-templates._create-step-way')
            @else
                @include('pages.report-templates._create-step-indicators')
            @endif

            <flux:error name="placement" />
        </div>

        <div class="sticky bottom-0 z-10 rounded-b-panel border-t border-panel-border bg-white/95 backdrop-blur dark:bg-surface-1/95" data-test="wizard-actions">
            <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                @if ($step > 1)
                    <x-ui.button wire:click="goToStep({{ $step - 1 }})" data-test="wizard-back">{{ __('report_template_wizard.previous') }}</x-ui.button>
                @else
                    <x-ui.button tone="ghost" :href="route('report-templates.index')" wire:navigate>{{ __('report_template_wizard.cancel') }}</x-ui.button>
                @endif

                @if ($step === 1)
                    <x-ui.button tone="primary" wire:click="chooseProposal" wire:loading.attr="disabled" data-test="wizard-next">{{ __('report_template_wizard.next') }}</x-ui.button>
                @elseif ($step === 2)
                    <x-ui.button tone="primary" wire:click="choosePlace" wire:loading.attr="disabled" data-test="wizard-next">{{ __('report_template_wizard.next') }}</x-ui.button>
                @elseif ($step === 3)
                    <x-ui.button tone="primary" wire:click="chooseWay" wire:loading.attr="disabled" data-test="wizard-next">{{ __('report_template_wizard.next') }}</x-ui.button>
                @else
                    <x-ui.button tone="primary" wire:click="save" wire:loading.attr="disabled" data-test="wizard-save">{{ __('report_template_wizard.save.'.$saveKey) }}</x-ui.button>
                @endif
            </div>
        </div>
    </x-ui.panel>
</div>
