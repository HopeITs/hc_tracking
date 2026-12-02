{{--
    The "Extra fields" fold of the template page (Task 2.7): the fields asked
    beside the lines and questions, in the order MEAL set, each with its type,
    when it is asked and whether it is required. The MEAL Manager adds, edits,
    moves (up/down within monthly or quarter end) and removes them; everyone
    else reads the list. A field removed from a confirmed template keeps its
    past answers (RemoveReportTemplateField). Expects $template and
    $canManageTemplate.
--}}
@use('App\Enums\ExtraFieldType')
@use('App\Enums\NarrativeQuestionFrequency')

@php
    $templateFields = $this->templateFields;
    $fieldGroups = $templateFields->groupBy(fn ($field): string => $field->frequency->value);
@endphp

<details id="fields" class="group rounded-panel border border-panel-border bg-white shadow-card dark:bg-surface-1 dark:shadow-raised" open wire:ignore.self data-section="fields">
    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-secondary-medium [&::-webkit-details-marker]:hidden">
        <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform group-open:rotate-90 rtl:-scale-x-100" aria-hidden="true" />
        <span class="text-base font-bold text-secondary-dark dark:text-ink">{{ __('extra_fields.library.heading') }}</span>
        <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-[11px] font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $templateFields->count() }}</span>
    </summary>

    <div class="flex flex-col gap-4 border-t border-panel-border px-4 py-4">
        <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('report_templates.settings.fields_help') }}</p>

        @foreach (NarrativeQuestionFrequency::cases() as $frequency)
            @php
                $group = $fieldGroups->get($frequency->value, collect())->values();
            @endphp
            @continue($group->isEmpty())

            <div class="flex flex-col gap-2" wire:key="template-field-group-{{ $frequency->value }}">
                <h3 class="text-sm font-bold text-secondary-dark dark:text-ink">{{ $frequency->label() }}</h3>
                @foreach ($group as $field)
                    <div wire:key="template-field-{{ $field->id }}" class="flex flex-wrap items-center gap-2 border-b border-panel-border pb-2 text-[15px]" data-template-field="{{ $field->id }}">
                        <span class="min-w-48 flex-1 break-words" dir="auto">{{ $field->localizedLabel() }}</span>
                        <span class="text-xs text-secondary-medium dark:text-ink-muted">{{ $field->type->label() }}@if ($field->is_required) · {{ __('extra_fields.library.required') }}@endif</span>
                        @if ($canManageTemplate)
                            <div class="flex items-center gap-1">
                                <x-ui.button size="sm" icon="arrow-up" class="min-h-11 md:min-h-9" wire:click="moveTemplateField({{ $field->id }}, 'up')" :disabled="$loop->first" aria-label="{{ __('report_templates.settings.field_move_up', ['label' => $field->localizedLabel()]) }}" data-test="template-field-up-{{ $field->id }}" />
                                <x-ui.button size="sm" icon="arrow-down" class="min-h-11 md:min-h-9" wire:click="moveTemplateField({{ $field->id }}, 'down')" :disabled="$loop->last" aria-label="{{ __('report_templates.settings.field_move_down', ['label' => $field->localizedLabel()]) }}" data-test="template-field-down-{{ $field->id }}" />
                                <x-ui.button size="sm" class="min-h-11 md:min-h-9" wire:click="editTemplateField({{ $field->id }})" aria-label="{{ __('report_templates.settings.field_edit', ['label' => $field->localizedLabel()]) }}" data-test="template-field-edit-{{ $field->id }}">{{ __('report_templates.settings.field_edit_button') }}</x-ui.button>
                                <x-ui.button size="sm" class="min-h-11 md:min-h-9" wire:click="removeTemplateField({{ $field->id }})" wire:confirm="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" aria-label="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" data-test="template-field-remove-{{ $field->id }}">{{ __('extra_fields.library.remove_button') }}</x-ui.button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach

        @if ($templateFields->isEmpty())
            <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="template-fields-empty">{{ __('extra_fields.library.empty') }}</p>
        @endif

        @if ($canManageTemplate)
            <form wire:submit="saveTemplateField" class="flex max-w-xl flex-col gap-3" data-test="template-field-form">
                <h3 class="text-sm font-bold text-secondary-dark dark:text-ink">{{ $editingTemplateFieldId === null ? __('extra_fields.library.add') : __('report_templates.settings.field_editing') }}</h3>
                <div class="flex flex-wrap gap-2">
                    <x-ui.form-input wire:model="fieldLabelEn" :label="__('extra_fields.library.label_en')" maxlength="150" class="min-w-48 flex-1" data-test="template-field-label-en" />
                    <x-ui.form-input wire:model="fieldLabelAr" :label="__('extra_fields.library.label_ar')" maxlength="150" class="min-w-48 flex-1" dir="rtl" data-test="template-field-label-ar" />
                </div>
                <div class="flex flex-wrap items-end gap-3 text-sm">
                    <label class="flex flex-col gap-1">{{ __('extra_fields.library.type') }}
                        <select wire:model.live="fieldType" class="min-h-11 rounded-lg border border-secondary-light bg-white px-2 dark:border-line-strong dark:bg-surface-2" data-test="template-field-type">
                            @foreach (ExtraFieldType::cases() as $type)
                                <option value="{{ $type->value }}">{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-1">{{ __('extra_fields.library.frequency') }}
                        <select wire:model="fieldFrequency" class="min-h-11 rounded-lg border border-secondary-light bg-white px-2 dark:border-line-strong dark:bg-surface-2" data-test="template-field-frequency">
                            @foreach (NarrativeQuestionFrequency::cases() as $frequency)
                                <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex min-h-11 items-center gap-2">
                        <input type="checkbox" wire:model="fieldRequired" class="size-5 shrink-0 accent-primary" data-test="template-field-required">
                        {{ __('extra_fields.library.required') }}
                    </label>
                </div>
                @if ($fieldType === ExtraFieldType::Choice->value)
                    <label class="flex flex-col gap-1 text-sm">{{ __('extra_fields.library.choices') }}
                        <textarea wire:model="fieldChoices" rows="3" dir="auto" class="rounded-lg border border-secondary-light bg-white px-2 py-1.5 dark:border-line-strong dark:bg-surface-2" data-test="template-field-choices"></textarea>
                    </label>
                    @error('fieldChoices')
                        <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-field-choices-error">{{ $message }}</p>
                    @enderror
                @endif
                @error('fieldType')
                    <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-field-type-error">{{ $message }}</p>
                @enderror
                @error('fieldLabelAr')
                    <p class="text-sm font-semibold text-status-critical" role="alert" data-test="template-field-error">{{ $message }}</p>
                @enderror
                <div class="flex flex-wrap gap-2">
                    <x-ui.button type="submit" tone="primary" class="min-h-11 md:min-h-9" wire:loading.attr="disabled" wire:target="saveTemplateField" data-test="template-field-save">{{ $editingTemplateFieldId === null ? __('extra_fields.library.add') : __('report_templates.settings.field_save') }}</x-ui.button>
                    @if ($editingTemplateFieldId !== null)
                        <x-ui.button type="button" class="min-h-11 md:min-h-9" wire:click="cancelTemplateFieldEdit" data-test="template-field-cancel">{{ __('report_templates.settings.field_cancel') }}</x-ui.button>
                    @endif
                </div>
            </form>
        @endif
    </div>
</details>
