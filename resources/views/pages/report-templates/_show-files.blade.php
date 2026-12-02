{{--
    The "Supporting files" fold of the template page (Task 2.7): the kinds of
    file every monthly report of this template must include. The MEAL Manager
    ticks and unticks kinds (at least one stays; a kind switched off in the
    evidence types list can still be unticked); everyone else reads the chosen
    kinds. Expects $template and $canManageTemplate.
--}}
@php
    $chosenFileTypes = $this->templateChosenFileTypeIds;
@endphp

<details id="files" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" open wire:ignore.self data-section="files">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('program_templates.show.supporting_files') }}</span>
        <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ count($chosenFileTypes) }}</span>
    </summary>

    <div class="flex flex-col gap-2 border-t border-panel-border px-4 py-4">
        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_help') }}</p>

        @forelse ($this->templateFileTypeOptions as $fileType)
            @continue(! $canManageTemplate && ! in_array($fileType->id, $chosenFileTypes, true))

            <label class="flex min-h-11 items-center gap-3 text-[15px]" wire:key="template-file-type-{{ $fileType->id }}-{{ $templateFileTypesRevision }}">
                @if ($canManageTemplate)
                    <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked(in_array($fileType->id, $chosenFileTypes, true)) wire:click="toggleTemplateFileType({{ $fileType->id }})" data-test="toggle-template-file-type">
                @else
                    <flux:icon.check variant="micro" class="size-4 shrink-0 text-secondary-dark dark:text-ink" aria-hidden="true" />
                @endif
                <span dir="auto">{{ $fileType->localizedName() }}</span>
                @unless ($fileType->is_active)
                    <span class="text-xs text-secondary-medium dark:text-ink-muted" data-test="file-type-switched-off">{{ __('program_templates.show.supporting_files_switched_off') }}</span>
                @endunless
            </label>
        @empty
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_empty') }}</p>
        @endforelse

        @error('fileTypes')
            <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-file-types-error">{{ $message }}</p>
        @enderror
    </div>
</details>
