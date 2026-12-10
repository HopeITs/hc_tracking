<?php

use App\Livewire\Concerns\Centers\ManagesCenterForm;
use App\Livewire\Concerns\Centers\ReadsCenters;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Centers (spec 2026-12-09, revised 2026-12-10): every physical center the
 * viewer may see, one card each, with search and filters. A center has no
 * page of its own: its eye opens its card on its proposal. Adding, changing
 * and deleting go through the proposal form's own path (ManagesCenterForm);
 * on a proposal the donor approved a change is a change request and a center
 * is stopped, never deleted.
 */
new #[Layout('layouts::desk'), Title('titles.centers')] class extends Component
{
    use ManagesCenterForm;
    use ReadsCenters;

    #[Url(except: '')]
    public string $search = '';

    /** A LocationState value, or '' for every state. */
    #[Url(except: '')]
    public string $state = '';

    #[Url(except: '')]
    public string $program = '';

    #[Url(except: '')]
    public string $city = '';

    #[Url(except: '')]
    public string $proposal = '';

    #[Url(except: '')]
    public string $responsible = '';

    /** Only the centers the viewer answers for (responsible or program manager). */
    #[Url(except: false)]
    public bool $mine = false;

    public int $shown = self::CenterPageSize;
};
?>

@php
    $shownCards = $this->centerCards;
    $total = $this->centerTotal;
    $filtersAreActive = $this->filtersAreActive();
    $options = $this->centerFilterOptions;
    $figures = $this->centerFigures;
@endphp

<x-desk.register
    class="@container/directory"
    heading-id="centers-heading"
    :title="__('common.centers')"
    :count="$total"
>
    <x-slot:figures>
        {{ trans_choice('centers.page.figures.running', $figures['running'], ['count' => $figures['running']]) }}
        · {{ trans_choice('centers.page.figures.waiting', $figures['waiting'], ['count' => $figures['waiting']]) }}
        · {{ trans_choice('centers.page.figures.stopped', $figures['stopped'], ['count' => $figures['stopped']]) }}
    </x-slot:figures>

    <x-slot:actions>
        @if ($this->canAddCenters)
            <button type="button" class="dk-btn dk-primary" wire:click="openCreateCenter" data-test="create-center-button" data-quick-create><x-desk.icon name="plus" />{{ __('centers.section.add_center') }}</button>
        @endif
    </x-slot:actions>

    <x-slot:search>
        <x-desk.register-search :label="__('centers.page.search_label')" :placeholder="__('centers.page.search_placeholder')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <x-slot:filters>
        <x-desk.strategy-chip :strategy="$this->strategyFilter" />

        <x-ui.header-filter-select :label="__('common.state')" wire:model.live="state" :value="$state">
            <option value="">{{ __('centers.page.all_states') }}</option>
            @foreach (\App\Enums\LocationState::cases() as $locationState)
                <option value="{{ $locationState->value }}">{{ $locationState->label() }}</option>
            @endforeach
        </x-ui.header-filter-select>

        <x-ui.header-filter-select :label="__('common.program')" wire:model.live="program" :value="$program">
            <option value="">{{ __('common.all_programs') }}</option>
            @foreach ($options['programs'] as $programId => $programName)
                <option value="{{ $programId }}">{{ $programName }}</option>
            @endforeach
        </x-ui.header-filter-select>

        <x-ui.header-filter-select :label="__('common.city')" wire:model.live="city" :value="$city">
            <option value="">{{ __('centers.page.all_cities') }}</option>
            @foreach ($options['cities'] as $cityId => $cityName)
                <option value="{{ $cityId }}">{{ $cityName }}</option>
            @endforeach
        </x-ui.header-filter-select>

        <x-ui.header-filter-select :label="__('common.proposal')" wire:model.live="proposal" :value="$proposal">
            <option value="">{{ __('centers.page.all_proposals') }}</option>
            @foreach ($options['proposals'] as $proposalId => $proposalName)
                <option value="{{ $proposalId }}">{{ $proposalName }}</option>
            @endforeach
        </x-ui.header-filter-select>

        <x-ui.header-filter-select :label="__('centers.card.responsible')" wire:model.live="responsible" :value="$responsible">
            <option value="">{{ __('centers.page.all_responsibles') }}</option>
            @foreach ($options['responsibles'] as $employeeId => $employeeName)
                <option value="{{ $employeeId }}">{{ $employeeName }}</option>
            @endforeach
        </x-ui.header-filter-select>

        <button type="button" class="dk-btn dk-sm" wire:click="toggleMine" aria-pressed="{{ $mine ? 'true' : 'false' }}" data-test="centers-mine-toggle">
            {{ __('centers.page.only_mine') }}
        </button>
    </x-slot:filters>

    <x-ui.panel :subtitle="trans_choice('centers.page.count_matching', $total, ['count' => $total])">
        <x-slot:toolbar>
            @if ($filtersAreActive)
                <flux:button size="sm" variant="ghost" class="text-secondary-medium! hover:bg-secondary-soft! dark:text-ink-muted!" wire:click="clearFilters" data-test="centers-clear-filters">{{ __('common.reset_filters') }}</flux:button>
            @endif
        </x-slot:toolbar>

        @if ($shownCards === [])
            <x-ui.empty-state
                icon="map-pin"
                :heading="$filtersAreActive ? __('centers.page.empty_filtered') : __('centers.page.empty')"
                :body="$filtersAreActive ? __('common.change_the_search_or_filters_and_try_again') : __('centers.page.empty_body')"
                data-test="centers-empty"
            >
                <x-slot:action>
                    @if ($filtersAreActive)
                        <x-ui.button size="sm" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-ui.button>
                    @elseif ($this->canAddCenters)
                        <x-ui.button size="sm" tone="primary" icon="plus" wire:click="openCreateCenter">{{ __('centers.section.add_center') }}</x-ui.button>
                    @endif
                </x-slot:action>
            </x-ui.empty-state>
        @else
            <div class="grid grid-cols-1 gap-3 p-3.5 @4xl/directory:grid-cols-2" data-centers-list>
                @foreach ($shownCards as $card)
                    @include('pages.centers._index-card', ['card' => $card])
                @endforeach
            </div>

            <div class="flex flex-col items-center gap-2 px-3.5 pb-4" data-test="centers-load-more-bar">
                <p class="text-xs tabular-nums text-secondary-medium dark:text-ink-muted" data-test="centers-shown-count">{{ __('centers.page.shown_count', ['shown' => count($shownCards), 'total' => $total]) }}</p>
                @if (count($shownCards) < $total)
                    <x-ui.button tone="secondary" size="sm" icon="chevron-down" wire:click="loadMoreCenters" wire:target="loadMoreCenters" wire:loading.attr="disabled" data-test="centers-load-more">
                        {{ __('centers.page.show_more', ['count' => min(self::CenterPageSize, $total - count($shownCards))]) }}
                    </x-ui.button>
                @endif
            </div>
        @endif
    </x-ui.panel>

    @include('pages.centers._index-modals')
</x-desk.register>
