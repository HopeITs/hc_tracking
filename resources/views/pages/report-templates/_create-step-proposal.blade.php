{{-- Step 1: the donor-approved proposal the template is for. --}}
<p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.proposal.help') }}</p>

@if ($this->proposalOptions->isEmpty())
    <x-ui.empty-state icon="clipboard-document-check" :heading="__('report_template_wizard.proposal.empty')" />
@else
    <div class="flex max-h-96 flex-col gap-2 overflow-y-auto" role="radiogroup" aria-label="{{ __('report_template_wizard.proposal.heading') }}">
        @foreach ($this->proposalOptions as $option)
            <label
                wire:key="wizard-proposal-{{ $option->id }}"
                class="flex cursor-pointer items-center gap-3 rounded-lg border border-secondary-soft px-3 py-3 has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:border-line dark:has-[:checked]:border-brand"
                data-proposal-option="{{ $option->id }}"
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
    <flux:error name="proposalId" />
@endif
