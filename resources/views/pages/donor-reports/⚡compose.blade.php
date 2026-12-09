<?php

use App\Actions\DonorReports\ComposeDonorReport;
use App\Actions\DonorReports\ComposeSpecialDonorReport;
use App\Actions\DonorReports\SaveSpecialDonorReport;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use App\Support\SpecialDonorReports;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| Special Donor Report Builder (2026-12-09): only reports outside the normal
| schedule. Program → its Active proposals of one donor → months inside
| their grants (outside and unfinished months locked) → parts, indicators
| and centers → save and track. The report on the right is composed live on
| every choice; nothing travels in the state but the choices themselves.
| Regular donor reports stay on the agreement and the Report Tracker.
*/
new #[Layout('layouts::desk'), Title('titles.donor_report_builder')] class extends Component
{
    /** Pre-ticks a proposal from the agreement or report page. */
    #[Url(as: 'proposal', except: '')]
    public string $proposalId = '';

    public ?int $programId = null;

    /** @var list<int> */
    public array $proposalIds = [];

    public string $search = '';

    public string $fromMonth = '';

    public string $toMonth = '';

    public string $anchorMonth = '';

    public string $quick = 'all';

    /** @var list<string> */
    public array $parts = ['indicators', 'narratives', 'files'];

    /** @var array<int, list<int>> proposal id => hidden indicator ids */
    public array $hiddenIndicators = [];

    /** @var array<int, list<int>> proposal id => hidden location ids */
    public array $hiddenCenters = [];

    public string $title = '';

    public string $audience = 'donor';

    public string $dueOn = '';

    public string $responsibleEmployeeId = '';

    public string $notes = '';

    public function mount(): void
    {
        Gate::authorize('reports.aggregate');

        $this->prefill();
    }

    /**
     * A ticked proposal that can no longer be used (no longer Active, lost
     * its agreement or grant dates, hidden from the person) is dropped
     * before anything else runs, and named, so the page never sticks.
     */
    public function hydrate(): void
    {
        $this->cleanState();

        if ($this->programId === null || $this->proposalIds === []) {
            return;
        }

        $usable = $this->proposalRows
            ->filter(fn (array $row): bool => $row['blocked'] === null)
            ->map(fn (array $row): int => $row['proposal']->id)
            ->all();
        $dropped = array_values(array_diff($this->proposalIds, $usable));

        if ($dropped === []) {
            return;
        }

        foreach ($dropped as $id) {
            $name = app(ComposeDonorReport::class)->visibleProposals($this->user())->whereKey($id)->value('name') ?? '#'.$id;
            $this->addError('proposalIds', __('donor_reports.special.proposal_not_eligible', ['name' => $name]));
            unset($this->hiddenIndicators[$id], $this->hiddenCenters[$id]);
        }

        $this->proposalIds = array_values(array_diff($this->proposalIds, $dropped));
        $this->forgetChoices();
    }

    /**
     * @return Collection<int, array{id: int, name: string, active: int}>
     */
    #[Computed]
    public function programs(): Collection
    {
        return SpecialDonorReports::programs($this->user());
    }

    /**
     * @return Collection<int, array{proposal: Proposal, blocked: string|null}>
     */
    #[Computed]
    public function proposalRows(): Collection
    {
        return $this->programId === null ? collect() : SpecialDonorReports::proposals($this->user(), $this->programId);
    }

    /**
     * The ticked proposals, in tick order.
     *
     * @return Collection<int, Proposal>
     */
    #[Computed]
    public function chosen(): Collection
    {
        $byId = $this->proposalRows->keyBy(fn (array $row): int => $row['proposal']->id);

        return collect($this->proposalIds)->map(fn (int $id): ?Proposal => $byId->get($id)['proposal'] ?? null)->filter()->values();
    }

    /**
     * @return array{start: string, end: string}|null
     */
    #[Computed]
    public function window(): ?array
    {
        return SpecialDonorReports::window($this->chosen);
    }

    /**
     * The year grids: every month of the chosen grants' years, each locked
     * when outside every grant or not finished yet.
     *
     * @return list<array{year: int, months: list<array{ym: string, label: string, state: string}>}>
     */
    #[Computed]
    public function monthGrid(): array
    {
        $window = $this->window;

        if ($window === null) {
            return [];
        }

        $chosen = $this->chosen;
        $lastYear = (int) $chosen->map(fn (Proposal $proposal): string => $proposal->effectiveDateEnd()->format('Y'))->max();
        $years = [];

        for ($year = (int) substr($window['start'], 0, 4); $year <= $lastYear; $year++) {
            $months = [];

            for ($month = 1; $month <= 12; $month++) {
                $ym = sprintf('%04d-%02d', $year, $month);
                $inGrant = $chosen->contains(fn (Proposal $proposal): bool => $ym >= $proposal->actual_date_begin->format('Y-m') && $ym <= $proposal->effectiveDateEnd()->format('Y-m'));
                $months[] = [
                    'ym' => $ym,
                    'label' => CarbonImmutable::createFromFormat('!Y-m', $ym)->translatedFormat('M'),
                    'state' => match (true) {
                        ! $inGrant => 'outside',
                        $ym > $window['end'] => 'future',
                        $this->anchorMonth === $ym, $this->anchorMonth === '' && ($ym === $this->fromMonth || $ym === $this->toMonth) => 'edge',
                        $this->anchorMonth === '' && $ym > $this->fromMonth && $ym < $this->toMonth => 'between',
                        default => 'open',
                    },
                ];
            }

            $years[] = ['year' => $year, 'months' => $months];
        }

        return $years;
    }

    /**
     * The report for the current choices, composed with every part so the
     * switches can say what exists; the page hides the parts that are off.
     *
     * @return array{snapshot: array<string, mixed>|null, error: string|null}
     */
    #[Computed]
    public function preview(): array
    {
        if ($this->programId === null || $this->proposalIds === [] || $this->fromMonth === '' || $this->anchorMonth !== '') {
            return ['snapshot' => null, 'error' => null];
        }

        $user = $this->user();
        $choices = [$this->programId, $this->proposalIds, $this->fromMonth, $this->toMonth, $this->hiddenIndicators, $this->hiddenCenters];
        // Kept for a few minutes per person and choice, so typing a name or a date never composes again (thunder speed).
        $key = 'special-donor-report-preview:'.$user->id.':'.(int) $this->canSeeMoney.':'.sha1((string) json_encode($choices));

        try {
            return ['snapshot' => Cache::remember($key, now()->addMinutes(5), fn (): array => app(ComposeSpecialDonorReport::class)->handle($user, $this->programId, $this->proposalIds, $this->fromMonth, $this->toMonth, [
                'parts' => SpecialDonorReports::PARTS,
                'hidden_indicators' => $this->hiddenIndicators,
                'hidden_centers' => $this->hiddenCenters,
            ])), 'error' => null];
        } catch (ValidationException $exception) {
            return ['snapshot' => null, 'error' => collect($exception->errors())->flatten()->first()];
        }
    }

    /**
     * What each part holds in the chosen months, over every ticked proposal.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function partCounts(): array
    {
        $counts = array_fill_keys(SpecialDonorReports::PARTS, 0);

        foreach ($this->preview['snapshot']['proposals'] ?? [] as $block) {
            foreach ($counts as $part => $count) {
                $counts[$part] = $count + (int) ($block['available'][$part] ?? 0);
            }
        }

        return $counts;
    }

    #[Computed]
    public function canSeeMoney(): bool
    {
        return $this->user()->can('funding-agreements.view');
    }

    /**
     * The first thing still missing before Save, or null when ready.
     */
    #[Computed]
    public function missing(): ?string
    {
        return match (true) {
            $this->programId === null => 'program',
            $this->proposalIds === [] => 'proposal',
            $this->fromMonth === '' || $this->anchorMonth !== '' => 'months',
            collect($this->preview['snapshot']['proposals'] ?? [])->contains(fn (array $block): bool => ($block['centers_chosen'] ?? 1) === 0) => 'centers',
            $this->shownParts() === [] => 'part',
            $this->dueOn === '' => 'due',
            $this->responsibleEmployeeId === '' => 'responsible',
            default => null,
        };
    }

    public function chooseProgram(int $programId): void
    {
        abort_unless($this->programs->contains(fn (array $program): bool => $program['id'] === $programId && $program['active'] > 0), 404);

        $this->resetChoices();
        $this->programId = $programId;
    }

    public function changeProgram(): void
    {
        $this->resetChoices();
        $this->programId = null;
    }

    public function toggleProposal(int $proposalId): void
    {
        if (in_array($proposalId, $this->proposalIds, true)) {
            $this->proposalIds = array_values(array_diff($this->proposalIds, [$proposalId]));
            unset($this->hiddenIndicators[$proposalId], $this->hiddenCenters[$proposalId]);
        } else {
            $row = $this->proposalRows->first(fn (array $row): bool => $row['proposal']->id === $proposalId);
            abort_if($row === null || $this->blockedReason($row) !== null, 404);
            $this->proposalIds[] = $proposalId;
        }

        $this->forgetChoices();
        $this->quickRange('all');
    }

    public function pickMonth(string $month): void
    {
        $window = $this->window;
        abort_if($window === null || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1 || $month < $window['start'] || $month > $window['end'], 404);

        $this->quick = '';

        if ($this->anchorMonth === '') {
            $this->anchorMonth = $month;
            $this->fromMonth = $this->toMonth = $month;
        } else {
            $this->fromMonth = min($this->anchorMonth, $month);
            $this->toMonth = max($this->anchorMonth, $month);
            $this->anchorMonth = '';
        }

        $this->forgetPreview();
    }

    public function quickRange(string $key): void
    {
        $window = $this->window;
        $this->anchorMonth = '';
        $this->quick = in_array($key, ['all', '3', '6', 'year'], true) ? $key : 'all';

        if ($window === null) {
            $this->fromMonth = $this->toMonth = '';
            $this->forgetPreview();

            return;
        }

        $end = CarbonImmutable::createFromFormat('!Y-m', $window['end']);
        $this->toMonth = $window['end'];
        $this->fromMonth = max($window['start'], match ($this->quick) {
            '3' => $end->subMonthsNoOverflow(2)->format('Y-m'),
            '6' => $end->subMonthsNoOverflow(5)->format('Y-m'),
            'year' => $end->format('Y').'-01',
            default => $window['start'],
        });

        $this->forgetPreview();
    }

    public function togglePart(string $part): void
    {
        abort_unless(in_array($part, SpecialDonorReports::PARTS, true) && ($part !== 'finance' || $this->canSeeMoney), 404);

        $this->parts = in_array($part, $this->parts, true)
            ? array_values(array_diff($this->parts, [$part]))
            : array_values(array_intersect(SpecialDonorReports::PARTS, [...$this->parts, $part]));
        unset($this->missing);
    }

    /**
     * Any value the browser sets is cleaned before the page renders with it:
     * a half-typed date or a tampered list never breaks the page.
     */
    public function updated(): void
    {
        $this->cleanState();
        $this->forgetChoices();

        // Ticked proposals always come with months: never render a range that is not there.
        if ($this->proposalIds !== [] && $this->fromMonth === '' && $this->anchorMonth === '') {
            $this->quickRange('all');
        }
    }

    public function toggleIndicator(int $proposalId, int $indicatorId): void
    {
        $this->hiddenIndicators = $this->toggleHidden($this->hiddenIndicators, $proposalId, $indicatorId);
        $this->forgetPreview();
    }

    public function toggleCenter(int $proposalId, int $locationId): void
    {
        $this->hiddenCenters = $this->toggleHidden($this->hiddenCenters, $proposalId, $locationId);
        $this->forgetPreview();
    }

    public function save(): void
    {
        Gate::authorize('reports.aggregate');

        $report = app(SaveSpecialDonorReport::class)->handle($this->user(), [
            'programId' => $this->programId,
            'proposalIds' => $this->proposalIds,
            'fromMonth' => $this->fromMonth,
            'toMonth' => $this->toMonth,
            'settings' => [
                'parts' => $this->shownParts(),
                'hidden_indicators' => $this->hiddenIndicators,
                'hidden_centers' => $this->hiddenCenters,
            ],
            'title' => $this->title,
            'audience' => $this->audience,
            'dueOn' => $this->dueOn,
            'responsibleEmployeeId' => $this->responsibleEmployeeId === '' ? null : (int) $this->responsibleEmployeeId,
            'notes' => $this->notes,
        ]);

        Flux::toast(variant: 'success', text: __('donor_reports.saved_toast', ['version' => $report->version]));

        $this->redirectRoute('donor-reports.show', $report, navigate: true);
    }

    /**
     * Why a proposal row cannot be ticked: its own block, or another donor
     * than the proposals already ticked.
     *
     * @param  array{proposal: Proposal, blocked: string|null}  $row
     */
    public function blockedReason(array $row): ?string
    {
        if ($row['blocked'] !== null) {
            return $row['blocked'];
        }

        $first = $this->chosen->first();

        return $first !== null && $first->donor_id !== $row['proposal']->donor_id && ! in_array($row['proposal']->id, $this->proposalIds, true)
            ? 'special.blocked.other_donor'
            : null;
    }

    /**
     * The program's location rows of a ticked proposal.
     *
     * @return Collection<int, ProposalLocation>
     */
    public function programCenters(Proposal $proposal): Collection
    {
        return $proposal->locations->filter(fn (ProposalLocation $row): bool => (int) $row->program_id === $this->programId)->values();
    }

    /**
     * The parts that are on and hold something.
     *
     * @return list<string>
     */
    public function shownParts(): array
    {
        return array_values(array_filter($this->parts, fn (string $part): bool => ($this->partCounts[$part] ?? 0) > 0
            && ($part !== 'finance' || $this->canSeeMoney)));
    }

    /**
     * A block with the switched-off parts taken out, for display.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    public function shownBlock(array $block): array
    {
        $shown = $this->shownParts();

        if (! in_array('indicators', $shown, true)) {
            unset($block['indicators'], $block['historical'], $block['activities']);
        }

        foreach (['narratives', 'files', 'finance'] as $part) {
            if (! in_array($part, $shown, true)) {
                unset($block[$part]);
            }
        }

        return $block;
    }

    /**
     * @param  array<int, list<int>>  $hidden
     * @return array<int, list<int>>
     */
    private function toggleHidden(array $hidden, int $proposalId, int $id): array
    {
        abort_unless(in_array($proposalId, $this->proposalIds, true), 404);

        $list = $hidden[$proposalId] ?? [];
        $list = in_array($id, $list, true) ? array_values(array_diff($list, [$id])) : [...$list, $id];

        if ($list === []) {
            unset($hidden[$proposalId]);
        } else {
            $hidden[$proposalId] = $list;
        }

        return $hidden;
    }

    private function prefill(): void
    {
        if ($this->proposalId === '' || ! ctype_digit($this->proposalId)) {
            return;
        }

        $proposal = SpecialDonorReports::activeProposals($this->user())->with('locations')->find((int) $this->proposalId);
        $programId = $proposal?->locations->pluck('program_id')->filter()->first();

        if ($programId === null) {
            return;
        }

        $this->programId = (int) $programId;
        $row = $this->proposalRows->first(fn (array $row): bool => $row['proposal']->id === $proposal->id);

        if ($row !== null && $row['blocked'] === null) {
            $this->proposalIds = [$proposal->id];
            $this->forgetChoices();
            $this->quickRange('all');
        }
    }

    /**
     * Public state can be set by the browser: keep every choice in the shape
     * the page expects, so a tampered value is ignored instead of breaking it.
     */
    private function cleanState(): void
    {
        $ids = fn (mixed $list): array => array_values(array_unique(array_map('intval', array_filter(is_array($list) ? $list : [], fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id))))));
        $lists = function (mixed $map) use ($ids): array {
            $clean = [];

            foreach (is_array($map) ? $map : [] as $key => $list) {
                if ((is_int($key) || ctype_digit((string) $key)) && ($values = $ids($list)) !== []) {
                    $clean[(int) $key] = $values;
                }
            }

            return $clean;
        };
        $month = fn (string $value): string => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1 ? $value : '';

        $this->proposalIds = $ids($this->proposalIds);
        $this->hiddenIndicators = $lists($this->hiddenIndicators);
        $this->hiddenCenters = $lists($this->hiddenCenters);
        $this->parts = array_values(array_intersect(SpecialDonorReports::PARTS, is_array($this->parts) ? $this->parts : []));
        $this->fromMonth = $month($this->fromMonth);
        $this->toMonth = $month($this->toMonth);
        $this->anchorMonth = $month($this->anchorMonth);
        $this->dueOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dueOn) === 1 && strtotime($this->dueOn) !== false ? $this->dueOn : '';
        $this->audience = in_array($this->audience, ['donor', 'internal'], true) ? $this->audience : 'donor';
    }

    private function resetChoices(): void
    {
        $this->proposalIds = [];
        $this->search = '';
        $this->hiddenIndicators = [];
        $this->hiddenCenters = [];
        $this->fromMonth = $this->toMonth = $this->anchorMonth = '';
        $this->quick = 'all';
        unset($this->proposalRows);
        $this->forgetChoices();
    }

    private function forgetChoices(): void
    {
        unset($this->chosen, $this->window);
        $this->forgetPreview();
    }

    private function forgetPreview(): void
    {
        unset($this->monthGrid, $this->preview, $this->partCounts, $this->missing);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
};
?>

@php
    $canOpenTracker = auth()->user()->can('reports.view');
    $backUrl = $canOpenTracker ? route('active-reports.index', ['kind' => 'donor']) : route('dashboard');
@endphp

<section class="@container flex w-full flex-1 flex-col gap-6 text-secondary-dark dark:text-ink" data-donor-report-builder>
    <x-ui.detail-header
        :back="\App\Support\BackUrl::for($backUrl)"
        id="donor-report-builder-heading"
        :breadcrumbs="[
            ['label' => $canOpenTracker ? __('titles.active_reports') : __('desk.your_desk'), 'url' => $backUrl],
            ['label' => __('navigation.donor_report_builder')],
        ]"
        :title="__('titles.donor_report_builder')"
    >
        <x-slot:meta>
            <span>{{ __('donor_reports.special.intro') }}</span>
        </x-slot:meta>
    </x-ui.detail-header>

    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,27rem)_minmax(0,1fr)]">
        @include('pages.donor-reports._builder-rail')
        @include('pages.donor-reports._builder-sheet')
    </div>
</section>
