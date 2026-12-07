{{--
    After the program logframes: one card per proposal that has its own logframe
    (often started from a program's). Each opens that proposal's Logical Framework tab.
    The section has its own search, program and donor filters; the page's top bar
    never narrows it. Every card is the same size (rows share one height, names
    clamp to two lines). Hidden for a user who may open no proposal.
--}}
@php
    $allProposalFrameworks = $this->allProposalFrameworks;
    $proposalFiltersAreActive = trim($proposalSearch) !== '' || $proposalProgram !== '' || $proposalDonor !== '';
@endphp

@if (auth()->user()->can('proposals.view') || $allProposalFrameworks->isNotEmpty())
    <section class="space-y-3 pt-2" aria-labelledby="proposal-logframes-heading" data-test="proposal-logframes">
        <div>
            <h2 id="proposal-logframes-heading" class="text-base font-bold text-secondary-dark dark:text-ink">
                {{ __('results_framework.proposal_logframes') }}
                <span class="ms-1 inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink" data-test="proposal-logframes-count">{{ $proposalFiltersAreActive ? $proposalFrameworks->count().' / '.$allProposalFrameworks->count() : $allProposalFrameworks->count() }}</span>
            </h2>
            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('results_framework.proposal_logframes_hint') }}</p>
        </div>

        @if ($allProposalFrameworks->isEmpty())
            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('results_framework.proposal_logframes_empty') }}</p>
        @else
            <div class="dk-reg-bar" role="group" aria-label="{{ __('results_framework.proposal_logframes_filters') }}" data-test="proposal-logframes-bar">
                <x-desk.register-search :label="__('results_framework.search_proposal_logframes')" :placeholder="__('results_framework.search_proposal_logframes')" wire:model.live.debounce.300ms="proposalSearch" data-test="proposal-logframes-search" />

                @if (count($this->proposalProgramOptions) > 1 || $proposalProgram !== '')
                    <x-ui.header-filter-select :label="__('common.program')" wire:model.live="proposalProgram" :value="$proposalProgram">
                        <option value="">{{ __('common.all_programs') }}</option>
                        @foreach ($this->proposalProgramOptions as $programId => $programName)
                            <option value="{{ $programId }}">{{ $programName }}</option>
                        @endforeach
                    </x-ui.header-filter-select>
                @endif

                @if (count($this->proposalDonorOptions) > 1 || $proposalDonor !== '')
                    <x-ui.header-filter-select :label="__('common.donor')" wire:model.live="proposalDonor" :value="$proposalDonor">
                        <option value="">{{ __('common.all_donors') }}</option>
                        @foreach ($this->proposalDonorOptions as $donorId => $donorName)
                            <option value="{{ $donorId }}">{{ $donorName }}</option>
                        @endforeach
                    </x-ui.header-filter-select>
                @endif

                @if ($proposalFiltersAreActive)
                    <flux:button size="sm" variant="ghost" class="text-secondary-medium! dark:text-ink-muted!" wire:click="clearProposalFilters" data-test="clear-proposal-filters">{{ __('common.reset_filters') }}</flux:button>
                @endif
            </div>

            @if ($proposalFrameworks->isEmpty())
                <p class="type-meta text-secondary-medium dark:text-ink-muted" data-test="proposal-logframes-none">{{ __('results_framework.proposal_logframes_none') }}</p>
            @else
                <ul class="grid auto-rows-fr grid-cols-1 gap-3 @md/directory:grid-cols-2 @3xl/directory:grid-cols-3 @6xl/directory:grid-cols-4">
                    @foreach ($proposalFrameworks as $proposalFramework)
                        <li wire:key="proposal-logframe-{{ $proposalFramework['id'] }}">
                            <a
                                href="{{ $proposalFramework['href'] }}"
                                wire:navigate
                                class="group flex h-full min-h-[4.25rem] items-center gap-3 rounded-xl border border-secondary-soft bg-white px-4 py-3 shadow-card transition-colors hover:border-primary dark:border-transparent dark:bg-surface-1 dark:shadow-raised dark:hover:border-brand-text"
                                aria-label="{{ __('results_framework.open_proposal_logframe', ['name' => $proposalFramework['name']]) }}"
                                data-test="proposal-logframe-card-{{ $proposalFramework['id'] }}"
                            >
                                <flux:icon.document-text variant="micro" class="size-4 shrink-0 text-secondary-medium group-hover:text-primary dark:text-ink-muted dark:group-hover:text-brand-text" aria-hidden="true" />
                                <span title="{{ $proposalFramework['name'] }}" class="min-w-0 flex-1 line-clamp-2 text-sm leading-5 font-semibold text-secondary-dark group-hover:text-primary dark:text-ink dark:group-hover:text-brand-text" dir="auto">{{ $proposalFramework['name'] }}</span>
                                <flux:icon.arrow-right variant="micro" class="size-4 shrink-0 text-secondary-medium rtl:-scale-x-100 dark:text-ink-muted" aria-hidden="true" />
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    </section>
@endif
