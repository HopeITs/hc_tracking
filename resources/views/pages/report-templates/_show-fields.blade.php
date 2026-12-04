{{--
    The "Extra fields" fold of the template page (Task 2.7, redesigned with
    Rami's notes of 2026-12-04): the fields asked beside the lines and
    questions, in two columns (every month / at quarter end), each with an
    icon of its type, whether it is required and its choices. Everyone reads
    them; the MEAL Manager presses Edit to move, edit and remove fields and to
    add one with a form that shows the field as the center will see it.
    Saving or removing a field goes through the confirm dialog
    (EditsTemplateSections); a move applies at once with a toast. A field
    removed from a confirmed template keeps its past answers
    (RemoveReportTemplateField). Expects $template and $canManageTemplate.
--}}
@use('App\Enums\ExtraFieldType')
@use('App\Enums\NarrativeQuestionFrequency')

@php
    $templateFields = $this->templateFields;
    $fieldGroups = $templateFields->groupBy(fn ($field): string => $field->frequency->value);
    $isEditingFields = $canManageTemplate && $editingTemplateSection === 'fields';
    $typeIcons = [
        ExtraFieldType::Number->value => 'hashtag',
        ExtraFieldType::ShortText->value => 'pencil',
        ExtraFieldType::LongText->value => 'bars-3-bottom-left',
        ExtraFieldType::Date->value => 'calendar-days',
        ExtraFieldType::YesNo->value => 'check-circle',
        ExtraFieldType::Choice->value => 'list-bullet',
    ];
    $iconDot = 'inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-primary text-white';
    /*
     * Each pill is `relative` so its sr-only radio (position: absolute) is
     * placed inside the pill. Without it the radio's containing block is the
     * page root, outside the .dk-page-scroll box, so it sits at its unscrolled
     * spot far below the window; a press focuses it and the browser scrolls
     * the overflow-hidden root to reach it, pushing the whole page up and
     * leaving a blank page below the form.
     */
    $choicePill = 'relative flex cursor-pointer flex-col items-center gap-1 rounded-xl border-2 px-2 py-2.5 text-center text-xs font-semibold transition border-secondary-soft text-secondary-dark has-[:checked]:border-primary has-[:checked]:text-primary dark:border-line dark:text-ink dark:has-[:checked]:text-ink';
    $whenPill = 'relative cursor-pointer rounded-full border px-3 py-1.5 text-sm font-semibold transition border-secondary-light text-secondary-dark has-[:checked]:border-primary has-[:checked]:bg-primary has-[:checked]:text-white dark:border-line-strong dark:text-ink';
    $previewField = new \App\Models\ReportTemplateField;
    $previewField->forceFill([
        'label_en' => $fieldLabelEn !== '' ? $fieldLabelEn : $fieldLabelAr,
        'label_ar' => $fieldLabelAr !== '' ? $fieldLabelAr : $fieldLabelEn,
        'type' => ExtraFieldType::tryFrom($fieldType) ?? ExtraFieldType::ShortText,
        'is_required' => $fieldRequired,
        'options' => array_values(array_filter(array_map('trim', preg_split('/\R/u', $fieldChoices) ?: []))),
    ]);
@endphp

<details id="fields" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" wire:ignore.self data-section="fields">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('extra_fields.library.heading') }}</span>
        <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $templateFields->count() }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border px-4 py-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <p class="min-w-0 flex-1 text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.settings.fields_help') }}</p>
            @include('pages.report-templates._show-section-actions', ['section' => 'fields', 'sectionTitle' => __('extra_fields.library.heading')])
        </div>

        @if ($templateFields->isEmpty() && ! $isEditingFields)
            <div class="flex flex-col items-center gap-2 rounded-xl border border-dashed border-secondary-light px-4 py-6 text-center dark:border-line-strong" data-test="template-fields-empty">
                <flux:icon.squares-plus class="size-7 text-secondary-medium dark:text-ink-muted" aria-hidden="true" />
                <p class="text-sm font-semibold text-secondary-dark dark:text-ink">{{ __('extra_fields.library.empty') }}</p>
                @if ($canManageTemplate)
                    <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('report_templates.fields.empty_hint') }}</p>
                @endif
            </div>
        @else
            <div class="grid gap-3 md:grid-cols-2">
                @foreach (NarrativeQuestionFrequency::cases() as $frequency)
                    @php
                        $group = $fieldGroups->get($frequency->value, collect())->values();
                    @endphp
                    <section class="flex min-w-0 flex-col rounded-xl border border-panel-border dark:border-line" wire:key="template-field-group-{{ $frequency->value }}">
                        <h3 class="flex items-center justify-between gap-2 border-b border-panel-border px-3 py-2 text-sm font-bold text-secondary-dark dark:border-line dark:text-ink">
                            <span>{{ __('report_templates.fields.when_'.$frequency->value) }}</span>
                            <span class="text-xs font-semibold tabular-nums text-secondary-medium dark:text-ink-muted">{{ $group->count() }}</span>
                        </h3>
                        @forelse ($group as $field)
                            <div wire:key="template-field-{{ $field->id }}" class="flex items-start gap-3 border-b border-panel-border/70 px-3 py-2.5 last:border-b-0 dark:border-line/60" data-template-field="{{ $field->id }}">
                                <span class="{{ $iconDot }}" aria-hidden="true"><flux:icon :name="$typeIcons[$field->type->value] ?? 'pencil'" variant="micro" class="size-4" /></span>
                                <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span class="text-[15px] font-semibold break-words text-secondary-dark dark:text-ink" dir="auto">{{ $field->localizedLabel() }}</span>
                                    <span class="flex flex-wrap items-center gap-1.5 text-xs text-secondary-medium dark:text-ink-muted">
                                        {{ $field->type->label() }}
                                        @if ($field->is_required)
                                            <span class="rounded-full bg-secondary-dark px-1.5 py-px text-[10px] font-bold text-white dark:bg-ink dark:text-surface-0">{{ __('extra_fields.library.required') }}</span>
                                        @endif
                                    </span>
                                    @if ($field->type === ExtraFieldType::Choice && ($field->options ?? []) !== [])
                                        <span class="text-xs text-secondary-medium dark:text-ink-muted" dir="auto">{{ implode(' · ', $field->options) }}</span>
                                    @endif
                                </div>
                                @if ($isEditingFields)
                                    <div class="flex shrink-0 items-center gap-0.5">
                                        <x-ui.button tone="ghost" size="sm" icon="arrow-up" class="min-h-11 md:min-h-9" wire:click="moveTemplateField({{ $field->id }}, 'up')" :disabled="$loop->first" aria-label="{{ __('report_templates.settings.field_move_up', ['label' => $field->localizedLabel()]) }}" data-test="template-field-up-{{ $field->id }}" />
                                        <x-ui.button tone="ghost" size="sm" icon="arrow-down" class="min-h-11 md:min-h-9" wire:click="moveTemplateField({{ $field->id }}, 'down')" :disabled="$loop->last" aria-label="{{ __('report_templates.settings.field_move_down', ['label' => $field->localizedLabel()]) }}" data-test="template-field-down-{{ $field->id }}" />
                                        <x-ui.button tone="ghost" size="sm" icon="pencil-square" class="min-h-11 md:min-h-9" wire:click="editTemplateField({{ $field->id }})" aria-label="{{ __('report_templates.settings.field_edit', ['label' => $field->localizedLabel()]) }}" data-test="template-field-edit-{{ $field->id }}" />
                                        <x-ui.button tone="ghost" size="sm" icon="trash" class="min-h-11 md:min-h-9" wire:click="askRemoveTemplateField({{ $field->id }})" aria-label="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" data-test="template-field-remove-{{ $field->id }}" />
                                    </div>
                                @endif
                            </div>
                        @empty
                            <p class="px-3 py-3 text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.fields.none_'.$frequency->value) }}</p>
                        @endforelse
                    </section>
                @endforeach
            </div>
        @endif

        @if ($isEditingFields)
            <form wire:submit="askSaveTemplateField" class="grid gap-4 rounded-xl border-2 border-primary p-4 lg:grid-cols-[minmax(0,1fr)_18rem]" data-test="template-field-form">
                <div class="flex min-w-0 flex-col gap-4">
                    <h3 class="text-base font-bold text-secondary-dark dark:text-ink">{{ $editingTemplateFieldId === null ? __('extra_fields.library.add') : __('report_templates.settings.field_editing') }}</h3>

                    <fieldset class="flex flex-col gap-2">
                        <legend class="type-label mb-1 text-secondary-medium dark:text-ink-muted">{{ __('report_templates.fields.step_type') }}</legend>
                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-6" data-test="template-field-type">
                            @foreach (ExtraFieldType::cases() as $type)
                                <label class="{{ $choicePill }}" wire:key="field-type-{{ $type->value }}">
                                    <input type="radio" class="sr-only" value="{{ $type->value }}" wire:model.live="fieldType">
                                    <flux:icon :name="$typeIcons[$type->value]" variant="micro" class="size-5" aria-hidden="true" />
                                    {{ $type->label() }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    <div class="flex flex-wrap gap-2">
                        <x-ui.form-input wire:model.live.debounce.400ms="fieldLabelEn" :label="__('extra_fields.library.label_en')" maxlength="150" class="min-w-48 flex-1" data-test="template-field-label-en" />
                        <x-ui.form-input wire:model.live.debounce.400ms="fieldLabelAr" :label="__('extra_fields.library.label_ar')" maxlength="150" class="min-w-48 flex-1" dir="rtl" data-test="template-field-label-ar" />
                    </div>
                    @error('fieldLabelAr')
                        <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-field-error">{{ $message }}</p>
                    @enderror

                    @if ($fieldType === ExtraFieldType::Choice->value)
                        <label class="flex flex-col gap-1 text-sm font-semibold">{{ __('extra_fields.library.choices') }}
                            <textarea wire:model.live.debounce.400ms="fieldChoices" rows="3" dir="auto" class="rounded-lg border border-secondary-light bg-white px-2 py-1.5 font-normal dark:border-line-strong dark:bg-surface-2" data-test="template-field-choices"></textarea>
                        </label>
                        @error('fieldChoices')
                            <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-field-choices-error">{{ $message }}</p>
                        @enderror
                    @endif

                    <div class="flex flex-wrap items-center gap-4">
                        <fieldset class="flex flex-wrap items-center gap-2" data-test="template-field-frequency">
                            <legend class="sr-only">{{ __('extra_fields.library.frequency') }}</legend>
                            <span class="type-label text-secondary-medium dark:text-ink-muted">{{ __('extra_fields.library.frequency') }}</span>
                            @foreach (NarrativeQuestionFrequency::cases() as $frequency)
                                <label class="{{ $whenPill }}" wire:key="field-when-{{ $frequency->value }}">
                                    <input type="radio" class="sr-only" value="{{ $frequency->value }}" wire:model="fieldFrequency">{{ __('report_templates.fields.when_'.$frequency->value) }}
                                </label>
                            @endforeach
                        </fieldset>
                        <label class="flex min-h-11 items-center gap-2 text-sm font-semibold">
                            <input type="checkbox" wire:model.live="fieldRequired" class="size-5 shrink-0 accent-primary" data-test="template-field-required">
                            {{ __('report_templates.fields.required_label') }}
                        </label>
                    </div>

                    @error('fieldType')
                        <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-field-type-error">{{ $message }}</p>
                    @enderror

                    <div class="flex flex-wrap gap-2">
                        <x-ui.button type="submit" tone="primary" icon="check" class="min-h-11 md:min-h-9" wire:loading.attr="disabled" wire:target="askSaveTemplateField" data-test="template-field-save">{{ $editingTemplateFieldId === null ? __('extra_fields.library.add') : __('report_templates.settings.field_save') }}</x-ui.button>
                        @if ($editingTemplateFieldId !== null)
                            <x-ui.button type="button" tone="ghost" class="min-h-11 md:min-h-9" wire:click="cancelTemplateFieldEdit" data-test="template-field-cancel">{{ __('report_templates.settings.field_cancel') }}</x-ui.button>
                        @endif
                    </div>
                </div>

                <aside class="flex flex-col gap-2 rounded-xl bg-secondary-soft/50 p-3 dark:bg-surface-2" aria-label="{{ __('report_templates.fields.preview_title') }}">
                    <p class="type-label text-secondary-medium dark:text-ink-muted">{{ __('report_templates.fields.preview_title') }}</p>
                    @if (trim($fieldLabelEn.$fieldLabelAr) === '')
                        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.fields.preview_empty') }}</p>
                    @else
                        @include('pages.report-templates._show-preview-field', ['field' => $previewField])
                    @endif
                </aside>
            </form>
        @endif
    </div>
</details>
