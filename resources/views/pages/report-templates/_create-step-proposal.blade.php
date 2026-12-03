{{-- Step 1: the donor-approved proposal the template is for. --}}
<p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.proposal.help') }}</p>

@if ($this->proposalOptions->isEmpty())
    <x-ui.empty-state icon="clipboard-document-check" :heading="__('report_template_wizard.proposal.empty')" />
@else
    {{-- Filters in the browser, so typing never waits on the server. --}}
    <div class="flex flex-col gap-2" x-data="{ search: '', shown: {{ $this->proposalOptions->count() }} }" x-effect="search; $nextTick(() => shown = $refs.list.querySelectorAll('[data-proposal-option]:not([hidden])').length)">
        <div class="flex items-center gap-3">
            <label class="relative min-w-0 flex-1">
                <span class="sr-only">{{ __('report_template_wizard.proposal.search') }}</span>
                <flux:icon.magnifying-glass variant="micro" class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-secondary-medium dark:text-ink-muted" />
                <input
                    type="search"
                    x-model="search"
                    placeholder="{{ __('report_template_wizard.proposal.search') }}"
                    class="w-full rounded-lg border border-secondary-light bg-white py-2 ps-9 pe-3 text-sm text-secondary-dark focus:border-primary focus:ring-primary dark:border-line-strong dark:bg-surface-2 dark:text-ink"
                    data-test="wizard-proposal-search"
                >
            </label>
            <span class="shrink-0 text-xs tabular-nums text-secondary-medium dark:text-ink-muted" x-text="@js(__('report_template_wizard.proposal.count', ['shown' => '__S__', 'total' => $this->proposalOptions->count()])).replace('__S__', shown)">{{ __('report_template_wizard.proposal.count', ['shown' => $this->proposalOptions->count(), 'total' => $this->proposalOptions->count()]) }}</span>
        </div>

        <div x-ref="list" class="flex max-h-96 flex-col gap-2 overflow-y-auto" role="radiogroup" aria-label="{{ __('report_template_wizard.proposal.heading') }}">
            @foreach ($this->proposalOptions as $option)
                <label
                    wire:key="wizard-proposal-{{ $option->id }}"
                    class="flex cursor-pointer items-center gap-3 rounded-lg border border-secondary-soft px-3 py-3 has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:border-line dark:has-[:checked]:border-brand"
                    data-proposal-option="{{ $option->id }}"
                    data-search="{{ mb_strtolower($option->name.' '.$option->internal_project_number) }}"
                    x-bind:hidden="search.trim() !== '' && ! $el.dataset.search.includes(search.trim().toLowerCase())"
                >
                    <input type="radio" wire:model="proposalId" value="{{ $option->id }}" class="size-4 shrink-0 accent-primary">
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-semibold" dir="auto">{{ $option->name }}</span>
                        @if (filled($option->internal_project_number))
                            <span class="block text-xs text-secondary-medium dark:text-ink-muted" dir="ltr">{{ $option->internal_project_number }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
        </div>
        <p x-cloak x-show="shown === 0" class="py-2 text-sm text-secondary-medium dark:text-ink-muted" data-test="wizard-proposal-no-match">{{ __('report_template_wizard.proposal.no_match') }}</p>
    </div>
    <flux:error name="proposalId" />
@endif
