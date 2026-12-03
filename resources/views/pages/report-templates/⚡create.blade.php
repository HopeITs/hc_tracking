<?php

use App\Actions\ReportTemplates\CreateReportTemplateForProposal;
use App\Actions\ReportTemplates\JoinReportTemplate;
use App\Actions\ReportTemplates\StartReportTemplate;
use App\Enums\ProposalStatus;
use App\Models\PlanIndicator;
use App\Models\ProgramTemplate;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Support\MonthlyReportNames;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use App\Support\ReportTemplatePrefiller;
use Flux\Flux;
use Illuminate\Support\Collection;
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
| (ReportPlace::key()), so a waiting placement opens the wizard at step 3.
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

    public function mount(): void
    {
        $this->authorizeBuild();

        if ($this->proposal === null) {
            $this->proposalId = '';
            $this->placeKey = '';
        } elseif ($this->placeEntry === null || ! $this->placeEntry['selectable']) {
            $this->placeKey = '';
            $this->step = 2;
        } else {
            $this->way = $this->placeEntry['state'] === 'free' ? 'new' : '';
            $this->step = 3;
        }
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
     * @return list<array{id: int, name: string, shared: bool, libraryId: int|null}>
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
                'name' => (string) $target->indicator->name,
                'shared' => in_array($target->indicator->library_indicator_id, $sharedLibraries, true),
                'libraryId' => $target->indicator->library_indicator_id,
            ])->all();
    }

    /**
     * Why the proposal's other targets are not listed at the place: none at
     * all, not linked to the library (named), at another place or shared,
     * or on a row with no center or field work yet (counted).
     *
     * @return array{noTargets: bool, unlinked: list<string>, otherPlace: int, noPlace: int}
     */
    #[Computed]
    public function missingTargets(): array
    {
        $reasons = ['noTargets' => false, 'unlinked' => [], 'otherPlace' => 0, 'noPlace' => 0];

        if ($this->proposal === null || $this->placeEntry === null || ! $this->placeEntry['selectable']) {
            return $reasons;
        }

        $planned = app(ReportTemplatePrefiller::class)->plannedLines($this->proposal, $this->placeEntry['place']);
        $all = PlanIndicator::query()->where('source_type', 'proposal')->where('source_id', $this->proposal->id)
            ->with('indicator')->orderBy('id')->get();
        $reasons['noTargets'] = $all->isEmpty();

        foreach ($all as $target) {
            if (array_key_exists($target->id, $planned['lines'])) {
                continue;
            }

            if (in_array($target->id, $planned['unlinked'], true)) {
                $reasons['unlinked'][] = (string) $target->indicator->name;

                continue;
            }

            $place = $target->place();

            if (! $target->all_centers && ($place === null || $place->isUnset())) {
                $reasons['noPlace']++;
            } else {
                $reasons['otherPlace']++;
            }
        }

        return $reasons;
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

        $this->placeKey = '';
        $this->step = 2;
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

        $this->way = $this->placeEntry['state'] === 'free' ? 'new' : '';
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

        $this->programTemplateId = $this->isJoining ? '' : (string) ($this->programTemplates->first()?->id ?? '');
        $this->selectedPlacementTargets = $this->defaultTargets();
        $this->step = 4;
    }

    /** "Start from" changed: tick what the program template chose, or every indicator with none. */
    public function updatedProgramTemplateId(): void
    {
        $this->forget();
        $this->selectedPlacementTargets = $this->defaultTargets();
    }

    /** Back to an earlier step; never forward, the steps validate on the way. */
    public function goToStep(int $step): void
    {
        $this->authorizeBuild();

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

        $ids = array_values(array_map(intval(...), $this->selectedPlacementTargets));

        if ($entry['state'] === 'free') {
            abort_unless($this->way === 'new', 422);
            $template = app(StartReportTemplate::class)->handle($proposal, $entry['place'], $from, $ids);
        } elseif ($this->way === 'create') {
            $template = app(CreateReportTemplateForProposal::class)->handle($proposal, $entry['place'], 'pending', $from, $ids);
        } else {
            $joined = $this->joinableTemplates->firstWhere('id', (int) $this->way) ?? abort(404);
            $template = app(JoinReportTemplate::class)->handle($proposal, $joined, $ids);
        }

        Flux::toast(variant: 'success', text: __('report_template_wizard.saved'));
        $this->redirectRoute('report-templates.show', $template, navigate: true);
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
        unset($this->proposalOptions, $this->proposal, $this->places, $this->placeEntry, $this->joinableTemplates, $this->isJoining, $this->targets, $this->missingTargets, $this->programTemplates);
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

    <x-ui.panel :title="__('report_template_wizard.'.$steps[$step - 1].'.heading')" :subtitle="__('report_template_wizard.step_of', ['current' => $step, 'total' => 4])" data-test="wizard-step-{{ $step }}">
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

        <x-slot:footer>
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
        </x-slot:footer>
    </x-ui.panel>
</div>
