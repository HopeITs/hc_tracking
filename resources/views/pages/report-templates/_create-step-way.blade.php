{{-- Step 3: a free place starts a new report; an occupied one joins a report or makes a separate one. --}}
<p class="type-meta text-secondary-medium dark:text-ink-muted" dir="auto">{{ $this->placeEntry['label'] ?? '' }}</p>

@if (($this->placeEntry['state'] ?? '') === 'free')
    <div class="rounded-lg border border-primary bg-secondary-soft/40 px-3 py-3 dark:border-brand" data-test="way-new">
        <p class="font-semibold">{{ __('report_template_wizard.way.new_title') }}</p>
        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_template_wizard.way.new_body') }}</p>
    </div>
@else
    <div class="flex flex-col gap-2" role="radiogroup" aria-label="{{ __('report_template_wizard.way.heading') }}">
        @foreach ($this->joinableTemplates as $option)
            <label
                wire:key="wizard-way-{{ $option->id }}"
                class="flex cursor-pointer items-start gap-3 rounded-lg border border-secondary-soft px-3 py-3 has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:border-line dark:has-[:checked]:border-brand"
                data-test="way-join-{{ $option->id }}"
            >
                <input type="radio" wire:model="way" value="{{ $option->id }}" class="mt-1 size-4 shrink-0 accent-primary">
                <span class="min-w-0">
                    <span class="block font-semibold">{{ __('report_templates.placement_join') }}</span>
                    <span class="block text-sm text-secondary-medium dark:text-ink-muted" dir="auto">{{ $option->proposals->pluck('name')->implode(' · ') }} · {{ __('report_templates.placement_confirmed_lines', ['count' => $option->confirmed_count]) }}</span>
                    <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.placement_join_help') }}</span>
                </span>
            </label>
        @endforeach
        <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-secondary-soft px-3 py-3 has-[:checked]:border-primary has-[:checked]:bg-secondary-soft/40 dark:border-line dark:has-[:checked]:border-brand" data-test="way-create">
            <input type="radio" wire:model="way" value="create" class="mt-1 size-4 shrink-0 accent-primary">
            <span class="min-w-0">
                <span class="block font-semibold">{{ __('report_template_wizard.way.create_title') }}</span>
                <span class="block text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.placement_create_help') }}</span>
            </span>
        </label>
    </div>
@endif
<flux:error name="way" />
