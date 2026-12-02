{{--
    The "Who fills the report" fold of the template page (Task 1.6). The main
    person and anyone beside them hear about every change to the template.
    The MEAL Manager edits the list (main person, "Add another person who
    fills it", remove); everyone else reads the names. Expects $template and
    $canManageTemplate.
--}}
@php
    $storedFillers = $template->fillers()->orderByDesc('is_main')->orderBy('id')->with('user')->get();
@endphp

<details id="fillers" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" open wire:ignore.self data-section="fillers" data-test="template-fillers">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('template_talk.fillers.title') }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border p-4">
        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('template_talk.fillers.help') }}</p>

        @if ($canManageTemplate)
            <form wire:submit="saveFillers" class="flex max-w-xl flex-col gap-3" data-test="template-fillers-form">
                <x-ui.form-select wire:model="mainFillerId" :label="__('template_talk.fillers.main_label')" :placeholder="__('template_talk.fillers.main_choose')" required data-test="template-main-filler">
                    @foreach ($this->fillerOptions as $option)
                        <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                    @endforeach
                </x-ui.form-select>

                @foreach ($otherFillerIds as $index => $otherId)
                    <div class="flex items-end gap-2" wire:key="other-filler-{{ $index }}" data-test="template-other-filler">
                        <x-ui.form-select wire:model="otherFillerIds.{{ $index }}" :label="__('template_talk.fillers.other_label')" :placeholder="__('template_talk.fillers.main_choose')" class="flex-1">
                            @foreach ($this->fillerOptions as $option)
                                <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                            @endforeach
                        </x-ui.form-select>
                        <x-ui.button tone="ghost" size="sm" icon="x-mark" type="button" class="min-h-11 md:min-h-9" wire:click="removeFillerRow({{ $index }})" :aria-label="__('template_talk.fillers.remove')" data-test="template-remove-filler" />
                    </div>
                @endforeach

                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button tone="secondary" size="sm" icon="plus" type="button" class="min-h-11 md:min-h-9" wire:click="addFillerRow" data-test="template-add-filler">
                        {{ __('template_talk.fillers.add') }}
                    </x-ui.button>
                    <x-ui.button tone="primary" size="sm" type="submit" class="min-h-11 md:min-h-9" wire:loading.attr="disabled" wire:target="saveFillers" data-test="template-save-fillers">
                        {{ __('template_talk.fillers.save') }}
                    </x-ui.button>
                </div>
            </form>
        @else
            @if ($storedFillers->isEmpty())
                <p class="text-sm italic text-secondary-medium dark:text-ink-muted">{{ __('template_talk.fillers.main_none') }}</p>
            @else
                <ul class="flex flex-col gap-1.5 text-sm" data-test="template-filler-list">
                    @foreach ($storedFillers as $filler)
                        <li class="flex items-center gap-2" dir="auto">
                            <span class="font-semibold text-secondary-dark dark:text-ink">{{ $filler->user->name }}</span>
                            @if ($filler->is_main)
                                <span class="rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ __('template_talk.fillers.main_tag') }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    </div>
</details>
