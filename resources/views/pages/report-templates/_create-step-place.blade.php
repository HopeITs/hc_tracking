{{-- Step 2: the place (city, program, center or field work) of the proposal. --}}
<p class="type-meta text-secondary-medium dark:text-ink-muted" dir="auto">{{ $this->proposal?->name }} · {{ __('report_template_wizard.place.help') }}</p>

<div class="flex flex-col gap-2" role="radiogroup" aria-label="{{ __('report_template_wizard.place.heading') }}">
    @foreach ($this->places as $entry)
        <label
            wire:key="wizard-place-{{ $entry['key'] }}"
            @class([
                'flex items-center gap-3 rounded-lg border border-secondary-soft px-3 py-3 dark:border-line',
                'cursor-pointer has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:has-[:checked]:border-brand' => $entry['selectable'],
                'opacity-60' => ! $entry['selectable'],
            ])
            data-place-option="{{ $entry['key'] }}"
            data-place-state="{{ $entry['state'] }}"
        >
            <input type="radio" wire:model="placeKey" value="{{ $entry['key'] }}" class="size-4 shrink-0 accent-primary" @disabled(! $entry['selectable'])>
            <span class="min-w-0 flex-1">
                <span class="block font-semibold" dir="auto">{{ $entry['label'] }}</span>
                <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.place.'.$entry['state']) }}</span>
            </span>
            @if ($entry['templateId'] !== null)
                <x-ui.button tone="ghost" size="sm" :href="route('report-templates.show', $entry['templateId'])" wire:navigate>{{ __('report_template_wizard.place.open') }}</x-ui.button>
            @endif
        </label>
    @endforeach
</div>
<flux:error name="placeKey" />
