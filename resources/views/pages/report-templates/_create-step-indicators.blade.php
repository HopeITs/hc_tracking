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

@php
    $targetInput = 'w-24 rounded-lg border border-secondary-light bg-white px-2 py-1.5 text-end tabular-nums text-secondary-dark focus:border-primary focus:ring-primary dark:border-line-strong dark:bg-surface-2 dark:text-ink';
@endphp

@php
    $indicatorTotal = count($this->targets) + count($this->newIndicators);
@endphp

<fieldset class="flex flex-col gap-2" data-test="wizard-indicators">
    <legend class="sr-only">{{ __('report_template_wizard.indicators.heading') }}</legend>
    @if ($indicatorTotal > 0)
        {{-- The count follows the ticks in the browser ($wire), with no round trip per tick. --}}
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-panel-border pb-2">
            <p class="text-sm font-bold text-secondary-dark dark:text-ink">
                {{ __('report_template_wizard.steps.indicators') }}
                <span
                    class="ms-1 text-xs font-semibold tabular-nums text-secondary-medium dark:text-ink-muted"
                    x-data
                    x-text="@js(__('report_template_wizard.indicators.ticked', ['count' => '__C__', 'total' => $indicatorTotal])).replace('__C__', $wire.selectedPlacementTargets.length + $wire.selectedIndicators.length)"
                    data-test="wizard-ticked-count"
                >{{ __('report_template_wizard.indicators.ticked', ['count' => count($selectedPlacementTargets) + count($selectedIndicators), 'total' => $indicatorTotal]) }}</span>
            </p>
            <p class="flex items-center gap-2 text-xs font-semibold">
                <button type="button" wire:click="tickAllIndicators" class="text-primary hover:underline dark:text-brand-text" data-test="wizard-tick-all">{{ __('report_template_wizard.indicators.tick_all') }}</button>
                <span class="text-secondary-light dark:text-line-strong" aria-hidden="true">·</span>
                <button type="button" wire:click="tickNoIndicators" class="text-primary hover:underline dark:text-brand-text" data-test="wizard-tick-none">{{ __('report_template_wizard.indicators.tick_none') }}</button>
            </p>
        </div>
    @endif
    <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ $this->isJoining ? __('report_template_wizard.indicators.help_join') : __('report_template_wizard.indicators.help') }}</p>

    @foreach ($this->targets as $target)
        <label class="flex items-start gap-2 rounded-lg px-1 py-1" wire:key="wizard-target-{{ $target['id'] }}">
            <input type="checkbox" wire:model="selectedPlacementTargets" value="{{ $target['id'] }}" @disabled($target['shared']) class="mt-1 size-4 shrink-0 accent-primary">
            <span dir="auto">
                {{ $target['name'] }}
                @if ($target['shared'])
                    <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.placement_shared') }}</span>
                @endif
            </span>
        </label>
    @endforeach

    @foreach ($this->newIndicators as $indicator)
        <div class="flex flex-wrap items-start gap-x-3 gap-y-1 rounded-lg px-1 py-1" wire:key="wizard-indicator-{{ $indicator['id'] }}" data-test="wizard-indicator-{{ $indicator['id'] }}">
            <label class="flex min-w-0 flex-1 items-start gap-2">
                <input type="checkbox" wire:model="selectedIndicators" value="{{ $indicator['id'] }}" class="mt-1 size-4 shrink-0 accent-primary">
                <span dir="auto">{{ $indicator['name'] }}</span>
            </label>
            <div class="flex flex-col items-end gap-1">
                <label class="flex items-center gap-2 text-xs text-secondary-medium dark:text-ink-muted">
                    {{ __('report_template_wizard.indicators.target') }}
                    <input type="number" min="0" step="any" @if ($indicator['percent']) max="100" @endif
                        wire:model="newTargets.{{ $indicator['id'] }}"
                        class="{{ $targetInput }}" data-test="wizard-new-target-{{ $indicator['id'] }}"
                        aria-label="{{ __('report_template_wizard.indicators.target') }} — {{ $indicator['name'] }}">
                    @if ($indicator['percent'])
                        <span aria-hidden="true">%</span>
                    @endif
                </label>
                <flux:error name="newTargets.{{ $indicator['id'] }}" />
            </div>
        </div>
    @endforeach

    @if ($this->targets === [] && $this->newIndicators === [])
        <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="wizard-no-indicators">{{ __('report_template_wizard.indicators.none') }}</p>
    @endif
    <flux:error name="selectedPlacementTargets" />
</fieldset>
