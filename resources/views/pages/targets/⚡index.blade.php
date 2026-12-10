<?php

use App\Enums\Period;
use App\Enums\ResultType;
use App\Livewire\Concerns\ChecksFinanceVisibility;
use App\Livewire\Concerns\Targets\FiltersTargets;
use App\Livewire\Concerns\Targets\ManagesTargetForm;
use App\Livewire\Concerns\Targets\NarrowsTargetFormOptions;
use App\Livewire\Concerns\Targets\ReadsTargets;
use App\Models\Indicator;
use App\Models\PlanIndicator;
use App\Support\Locations\LocationRedirects;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::desk'), Title('titles.targets')] class extends Component {
    use ChecksFinanceVisibility;
    use FiltersTargets;
    use ManagesTargetForm;
    use NarrowsTargetFormOptions;
    use ReadsTargets;
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $sourceType = '';

    /**
     * The location row a target is committed at (Y-16, D-93), or `none` for
     * an organisation-wide target. An old `?project=<id>` link is translated
     * once in mount() to the row that took that project over (D-94).
     */
    #[Url(except: '')]
    public string $location = '';

    #[Url(except: '')]
    public string $period = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $donor = '';

    #[Url(except: '')]
    public string $program = '';

    #[Url(except: '')]
    public string $year = '';

    /**
     * Narrows the page to one indicator, or to every indicator on one result.
     *
     * Set by deep links from the results framework and the indicator
     * directory rather than by a header picker, so it is shown as a removable
     * chip above the list.
     */
    #[Url(except: '')]
    public string $indicator = '';

    #[Url(except: '')]
    public string $result = '';

    /**
     * `?create=1` (with `?indicator=`) opens the commit form, already tied to
     * that indicator — the "Commit a target" step from the indicator chain.
     */
    public function mount(): void
    {
        $this->adoptLegacyProjectFilter();

        if (request()->boolean('create') && Gate::allows('targets.create')) {
            $this->openCreateModal();

            if ($this->indicator !== '' && Indicator::query()->whereKey((int) $this->indicator)->exists()) {
                $this->targetIndicatorId = $this->indicator;
                $this->updatedTargetIndicatorId();
            }
        }
    }

    /**
     * An old saved `?project=<retired project id>` link still opens the right
     * targets (Y-16): the row that took that project over answers for it (D-94), the
     * same courtesy Y-05 gave the matrix's `?center=`. `?project=none` keeps
     * its meaning. Kept on purpose for old saved links (the project removal
     * of 2026-12-09 kept it too).
     */
    private function adoptLegacyProjectFilter(): void
    {
        if ($this->location !== '') {
            return;
        }

        $legacy = (string) request()->query('project', '');

        if ($legacy === 'none') {
            $this->location = 'none';

            return;
        }

        if ($legacy !== '' && ctype_digit($legacy)) {
            $this->location = (string) (app(LocationRedirects::class)->rowFor((int) $legacy)?->id ?? '');
        }
    }
};
?>

@php
    $filtersAreActive = $search !== '' || $sourceType !== '' || $location !== '' || $period !== '' || $status !== '' || $donor !== '' || $program !== '' || $year !== '' || $indicator !== '' || $result !== '';
    $scopeLabel = match (true) {
        $indicator !== '' => __('targets.indicator_scope', ['name' => App\Models\Indicator::query()->whereKey((int) $indicator)->value('name') ?? '—']),
        $result !== '' => __('targets.result_scope', ['statement' => Str::limit(App\Models\Result::query()->whereKey((int) $result)->value('statement') ?? '—', 60)]),
        default => null,
    };
    $sourceTypeLabels = ['annual_plan' => __('common.annual_plan'), 'proposal' => __('common.proposal')];
    $donorRelation = $this->donorRelation();
    $canViewBudgets = $this->canViewAgreements();
    $canOpenProposals = auth()->user()->can('proposals.view');
    $canOpenDonors = auth()->user()->can('donors.view');
    $pulse = $this->pulse;
    $statusMeta = [
        'achieved' => ['label' => __('targets.status_achieved'), 'count' => $pulse['achieved'], 'fill' => 'bg-status-good', 'text' => 'text-status-good', 'dot' => 'bg-status-good'],
        'in_progress' => ['label' => __('targets.status_in_progress'), 'count' => $pulse['in_progress'], 'fill' => 'bg-secondary-dark dark:bg-ink-muted', 'text' => 'text-secondary-dark dark:text-ink', 'dot' => 'bg-secondary-dark dark:bg-ink-muted'],
        'not_started' => ['label' => __('targets.status_not_started'), 'count' => $pulse['not_started'], 'fill' => 'bg-secondary-light', 'text' => 'text-secondary-light', 'dot' => 'bg-secondary-light'],
    ];
    $formatValue = fn (float $value): string => fmod($value, 1.0) === 0.0 ? number_format($value) : number_format($value, 2);
    $resultMark = fn (?ResultType $type): string => match ($type) {
        ResultType::Impact => 'bg-secondary-dark ring-secondary-dark dark:bg-ink dark:ring-ink',
        ResultType::Outcome => 'bg-primary ring-primary',
        ResultType::Output, null => 'bg-white ring-secondary-light dark:bg-surface-1',
        ResultType::Activity => 'bg-transparent ring-secondary-medium dark:ring-ink-muted',
        ResultType::CrossCutting => 'bg-secondary-light ring-secondary-light dark:bg-ink-muted dark:ring-ink-muted',
    };
    $deletingTargetName = $deletingTargetId === null ? null : Indicator::query()->whereKey(PlanIndicator::query()->whereKey($deletingTargetId)->value('indicator_id'))->value('name');
    $groups = $this->targets->groupBy(fn ($target) => $target->indicator->result_id);
@endphp

<x-desk.register
    class="@container/directory admin-directory"
    heading-id="target-directory-heading"
    :title="__('common.targets')"
    :count="$this->matchingCount"
>
    <x-slot:actions>
            @can('targets.create')<x-ui.button tone="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-target-button" data-quick-create>
                {{ __('targets.commit_target') }}
            </x-ui.button>@endcan
        </x-slot:actions>
    <x-slot:search>
        <x-desk.register-search :label="__('targets.search_targets')" :placeholder="__('common.indicator_name')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>
    <x-slot:filters>
            <x-ui.header-filter-select :label="__('common.program')" wire:model.live="program" :value="$program">
                <option value="">{{ __('targets.any_program') }}</option>
                @foreach ($this->programOptions as $programOption)
                    <option value="{{ $programOption->id }}">{{ $programOption->name }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <div class="contents" x-data="{ open: @js($sourceType !== '' || $location !== '' || $period !== '' || $donor !== '' || $year !== '') }">
                <button type="button" class="dk-btn" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" data-test="more-filters-button">
                    <flux:icon.adjustments-horizontal variant="micro" class="size-4" />
                    {{ __('targets.more_filters') }}
                </button>

                <div class="contents" x-show="open" x-cloak>
                    <x-ui.header-filter-select :label="__('targets.committed_in')" wire:model.live="sourceType" :value="$sourceType">
                        <option value="">{{ __('targets.any_source') }}</option>
                        @foreach ($sourceTypeLabels as $sourceKey => $sourceLabel)
                            <option value="{{ $sourceKey }}">{{ $sourceLabel }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('common.center')" wire:model.live="location" :value="$location">
                        <option value="">{{ __('targets.any_center') }}</option>
                        <option value="none">{{ __('common.organisation_wide') }}</option>
                        @foreach ($this->locationOptions as $locationOption)
                            <option value="{{ $locationOption['id'] }}" dir="auto">{{ $locationOption['label'] }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('common.period')" wire:model.live="period" :value="$period">
                        <option value="">{{ __('targets.all_periods') }}</option>
                        @foreach (Period::cases() as $periodCase)
                            <option value="{{ $periodCase->value }}">{{ $periodCase->label() }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('targets.donor')" wire:model.live="donor" :value="$donor">
                        <option value="">{{ __('targets.any_donor') }}</option>
                        @foreach ($this->donorOptions as $donorOption)
                            <option value="{{ $donorOption->id }}">{{ $donorOption->name }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('targets.year')" wire:model.live="year" :value="$year">
                        <option value="">{{ __('targets.all_years') }}</option>
                        @foreach ($this->yearOptions as $yearOption)
                            <option value="{{ $yearOption }}">{{ $yearOption }}</option>
                        @endforeach
                    </x-ui.header-filter-select>
                </div>
            </div>
        </x-slot:filters>


    {{-- Headline: one sentence and three buttons that filter the list. --}}
    @include('pages.targets._index-pulse')

    @include('pages.targets._index-list')

    @include('pages.targets._index-target-modal')

    <x-ui.confirm-modal
        permanent
        wire:model="showDeleteModal"
        close="cancelDelete"
        :title="__('targets.delete_named_target', ['name' => $deletingTargetName ?? '—'])"
        :message="__('targets.only_a_target_with_no_reports_can_be_deleted_otherwise_every')"
        confirm="deleteTarget"
        :confirm-label="__('targets.delete_target')"
        confirm-test="confirm-delete-target"
    />
</x-desk.register>
