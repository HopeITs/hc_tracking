{{-- Step 4: "Start from" (not when joining) and the indicators of the proposal at the place. --}}
@if (! $this->isJoining)
    <fieldset class="flex flex-col gap-2" data-test="start-from">
        <legend class="text-sm font-bold">{{ __('report_template_wizard.indicators.start_from') }}</legend>
        <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.indicators.start_from_help') }}</p>

        @foreach ($this->programTemplates as $option)
            <label
                wire:key="wizard-from-{{ $option->id }}"
                class="flex cursor-pointer items-start gap-3 rounded-lg border border-secondary-soft px-3 py-3 has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:border-line dark:has-[:checked]:border-brand"
                data-test="start-from-{{ $option->id }}"
            >
                <input type="radio" wire:model.live="programTemplateId" value="{{ $option->id }}" class="mt-1 size-4 shrink-0 accent-primary">
                <span class="min-w-0">
                    <span class="block font-semibold" dir="auto">{{ $option->name }}</span>
                    <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ trans_choice('program_templates.library.indicators_count', $option->indicators_count) }} · {{ trans_choice('program_templates.library.questions_count', $option->questions_count) }}</span>
                </span>
            </label>
        @endforeach

        <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-secondary-soft px-3 py-3 has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:border-line dark:has-[:checked]:border-brand" data-test="start-from-none">
            <input type="radio" wire:model.live="programTemplateId" value="" class="mt-1 size-4 shrink-0 accent-primary">
            <span class="min-w-0">
                <span class="block font-semibold">{{ __('report_template_wizard.indicators.start_from_none') }}</span>
                <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.indicators.start_from_none_body') }}</span>
            </span>
        </label>
        <flux:error name="programTemplateId" />
    </fieldset>
@endif

<fieldset class="flex flex-col gap-2" data-test="wizard-indicators">
    <legend class="text-sm font-bold">{{ __('report_template_wizard.indicators.heading') }}</legend>
    <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ $this->isJoining ? __('report_template_wizard.indicators.help_join') : __('report_template_wizard.indicators.help') }}</p>

    @forelse ($this->targets as $target)
        <label class="flex items-start gap-2 rounded-lg px-1 py-1" wire:key="wizard-target-{{ $target['id'] }}">
            <input type="checkbox" wire:model="selectedPlacementTargets" value="{{ $target['id'] }}" @disabled($target['shared']) class="mt-1 size-4 shrink-0 accent-primary">
            <span dir="auto">
                {{ $target['name'] }}
                @if ($target['shared'])
                    <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.placement_shared') }}</span>
                @endif
            </span>
        </label>
    @empty
        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.indicators.none') }}</p>
    @endforelse
    <flux:error name="selectedPlacementTargets" />
</fieldset>
