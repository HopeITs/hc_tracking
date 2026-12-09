{{--
    The "Supporting files" fold of the template page (Task 2.7, redesigned
    with Rami's notes of 2026-12-04): the kinds of file the monthly reports of
    this template ask for, each Required (Send waits for it) or Optional, with
    a short note telling the center what to attach. Read mode shows each kind
    as a card. The MEAL Manager presses Edit to tick kinds, switch Required /
    Optional, write the notes and add a new kind to the shared list, then
    saves through the confirm dialog (EditsTemplateSections). At least one
    kind stays asked. Expects $template and $canManageTemplate.
--}}
@php
    $chosenFileTypes = $this->templateChosenFileTypeIds;
    $fileSettings = $this->templateFileTypeSettings;
    $isEditingFiles = $canManageTemplate && $editingTemplateSection === 'files';
    /* Send owes only the active required kinds (MonthlyReportSupportingFiles), so a switched off kind is not counted as required. */
    $activeFileTypeIds = $this->templateFileTypeOptions->where('is_active', true)->modelKeys();
    $requiredCount = collect($fileSettings)->only($activeFileTypeIds)->where('is_required', true)->count();
    $needBadge = fn (bool $required): string => $required
        ? 'rounded-full bg-secondary-dark px-2 py-0.5 text-[11px] font-bold text-white dark:bg-ink dark:text-surface-0'
        : 'rounded-full border border-secondary-light px-2 py-0.5 text-[11px] font-semibold text-secondary-medium dark:border-line-strong dark:text-ink-muted';
    $pill = 'relative cursor-pointer rounded-full border px-3 py-1 text-xs font-semibold transition has-[:checked]:border-primary has-[:checked]:bg-primary has-[:checked]:text-white border-secondary-light text-secondary-dark dark:border-line-strong dark:text-ink';
@endphp

<details id="files" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" wire:ignore.self data-section="files">
    <summary class="flex min-h-12 cursor-pointer list-none flex-wrap items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('program_templates.show.supporting_files') }}</span>
        <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ count($chosenFileTypes) }}</span>
        <span class="text-xs text-secondary-medium dark:text-ink-muted">{{ trans_choice('report_templates.files.summary', count($chosenFileTypes), ['count' => count($chosenFileTypes), 'required' => $requiredCount]) }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border px-4 py-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <p class="min-w-0 flex-1 text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.files.help') }}</p>
            @include('pages.report-templates._show-section-actions', ['section' => 'files', 'sectionTitle' => __('program_templates.show.supporting_files')])
        </div>

        @if ($isEditingFiles)
            <div class="flex flex-col divide-y divide-panel-border rounded-xl border border-primary dark:divide-line" data-test="template-files-form">
                @forelse ($this->templateFileTypeOptions as $fileType)
                    @php
                        $isAsked = in_array((string) $fileType->id, $draftFileTypeIds, true);
                    @endphp
                    <div class="flex flex-col gap-2 px-3 py-3" wire:key="template-file-type-{{ $fileType->id }}" data-file-kind="{{ $fileType->id }}">
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="flex min-h-11 min-w-0 flex-1 items-center gap-3 text-[15px] font-semibold">
                                <input type="checkbox" class="size-5 shrink-0 accent-primary" value="{{ $fileType->id }}" wire:model.live="draftFileTypeIds" data-test="toggle-template-file-type" aria-label="{{ __('report_templates.files.ask') }}: {{ $fileType->localizedName() }}">
                                <span dir="auto">{{ $fileType->localizedName() }}</span>
                                @unless ($fileType->is_active)
                                    <span class="text-xs font-normal text-secondary-medium dark:text-ink-muted" data-test="file-type-switched-off">{{ __('program_templates.show.supporting_files_switched_off') }}</span>
                                @endunless
                            </label>
                            @if ($isAsked)
                                <div class="flex items-center gap-1.5" role="radiogroup" aria-label="{{ $fileType->localizedName() }}">
                                    <label class="{{ $pill }}">
                                        <input type="radio" class="sr-only" value="1" wire:model.live="draftFileRequired.{{ $fileType->id }}" data-test="file-kind-required-{{ $fileType->id }}">{{ __('report_templates.files.required') }}
                                    </label>
                                    <label class="{{ $pill }}">
                                        <input type="radio" class="sr-only" value="0" wire:model.live="draftFileRequired.{{ $fileType->id }}" data-test="file-kind-optional-{{ $fileType->id }}">{{ __('report_templates.files.optional') }}
                                    </label>
                                </div>
                            @endif
                        </div>
                        @if ($isAsked)
                            <div class="flex flex-col gap-1 ps-8">
                                <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ ($draftFileRequired[$fileType->id] ?? '1') !== '0' ? __('report_templates.files.required_help') : __('report_templates.files.optional_help') }}</p>
                                <x-ui.form-input wire:model="draftFileInstructions.{{ $fileType->id }}" :label="__('report_templates.files.instruction_label')" :placeholder="__('report_templates.files.instruction_placeholder')" maxlength="255" dir="auto" data-test="file-kind-instruction-{{ $fileType->id }}" />
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="px-3 py-3 text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_empty') }}</p>
                @endforelse

                <form wire:submit="addTemplateFileKind" class="flex flex-col gap-2 bg-secondary-soft/40 px-3 py-3 dark:bg-surface-2" data-test="template-add-file-kind">
                    <p class="text-sm font-bold text-secondary-dark dark:text-ink">{{ __('report_templates.files.add_kind') }}</p>
                    <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.files.add_kind_help') }}</p>
                    <div class="flex flex-wrap items-end gap-2">
                        <x-ui.form-input wire:model="newFileKindAr" :label="__('report_templates.files.name_ar')" dir="rtl" maxlength="150" class="min-w-48 flex-1" data-test="new-file-kind-ar" />
                        <x-ui.form-input wire:model="newFileKindEn" :label="__('report_templates.files.name_en')" maxlength="150" class="min-w-48 flex-1" data-test="new-file-kind-en" />
                        <x-ui.button type="submit" tone="secondary" size="sm" icon="plus" class="min-h-11" wire:target="addTemplateFileKind" wire:loading.attr="disabled">{{ __('report_templates.files.add_kind_button') }}</x-ui.button>
                    </div>
                    @error('newFileKindAr')
                        <p class="text-sm font-semibold text-status-critical" role="alert">{{ $message }}</p>
                    @enderror
                </form>
            </div>
        @elseif ($chosenFileTypes === [])
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.files.none_asked') }}</p>
        @else
            <ul class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3" data-test="template-files-list">
                @foreach ($this->templateFileTypeOptions as $fileType)
                    @continue(! in_array($fileType->id, $chosenFileTypes, true))
                    @php
                        $setting = $fileSettings[$fileType->id] ?? ['is_required' => true, 'instruction' => null];
                    @endphp

                    <li class="flex min-w-0 flex-col gap-1.5 rounded-xl border border-panel-border p-3 dark:border-line" wire:key="template-file-type-{{ $fileType->id }}">
                        <div class="flex items-start justify-between gap-2">
                            <span class="flex min-w-0 items-center gap-2 text-[15px] font-semibold text-secondary-dark dark:text-ink">
                                <flux:icon.paper-clip variant="micro" class="size-4 shrink-0 text-primary" aria-hidden="true" />
                                <span class="truncate" dir="auto">{{ $fileType->localizedName() }}</span>
                            </span>
                            <span class="{{ $needBadge($setting['is_required']) }}">{{ $setting['is_required'] ? __('report_templates.files.required') : __('report_templates.files.optional') }}</span>
                        </div>
                        @if (filled($setting['instruction']))
                            <p class="text-sm text-secondary-medium dark:text-ink-muted" dir="auto">{{ $setting['instruction'] }}</p>
                        @endif
                        @unless ($fileType->is_active)
                            <span class="text-xs text-secondary-medium dark:text-ink-muted" data-test="file-type-switched-off">{{ __('program_templates.show.supporting_files_switched_off') }}</span>
                        @endunless
                    </li>
                @endforeach
            </ul>
        @endif

        @error('fileTypes')
            <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-file-types-error">{{ $message }}</p>
        @enderror
    </div>
</details>
