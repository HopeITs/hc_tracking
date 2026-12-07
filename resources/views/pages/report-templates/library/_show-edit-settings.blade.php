{{--
    The editor's narrow column on a library template: its name, the
    beneficiaries table settings, the supporting file kinds and the extra
    fields. Only the MEAL Manager reaches it. Included by ⚡show.blade.php
    while $editing is on.
--}}
@use('App\Enums\ExtraFieldType')
@use('App\Enums\NarrativeQuestionFrequency')

@php
    $chosenFileTypes = $template->requiredFileTypes->modelKeys();
    $help = 'type-meta text-secondary-medium dark:text-ink-muted';
    $select = 'min-h-10 rounded-lg border border-secondary-light bg-white px-2 dark:border-line-strong dark:bg-surface-2';
@endphp

<x-ui.panel :title="__('program_templates.show.name')" data-test="program-template-name">
    <form wire:submit="saveName" class="flex flex-wrap items-end gap-2 p-4">
        <x-ui.form-input wire:model="name" :label="__('program_templates.show.name')" maxlength="150" class="min-w-52 flex-1" data-test="program-template-name-input" />
        <x-ui.button type="submit" data-test="save-program-template-name">{{ __('program_templates.show.rename') }}</x-ui.button>
    </form>
</x-ui.panel>

<x-ui.panel :title="__('program_templates.show.beneficiaries')" data-test="program-template-beneficiaries">
    <div class="flex flex-col gap-3 p-4">
        <p class="{{ $help }}">{{ __('program_templates.show.beneficiaries_help') }}</p>

        <label class="flex items-center gap-3 text-[15px]" wire:key="pt-tracks-people-reached-{{ $checkboxRevision }}">
            <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked($template->tracks_people_reached) wire:click="toggleTracksPeopleReached" data-test="toggle-tracks-people-reached">
            {{ __('program_templates.show.tracks_people_reached') }}
        </label>

        <label class="flex items-center gap-3 text-[15px]" wire:key="pt-splits-by-age-{{ $checkboxRevision }}">
            <input type="checkbox" class="size-5 shrink-0 accent-primary" @checked($template->splits_by_age) wire:click="toggleSplitsByAge" data-test="toggle-splits-by-age">
            {{ __('program_templates.show.splits_by_age') }}
        </label>

        @if ($template->splits_by_age)
            <form wire:submit="saveAgeGroups" class="flex flex-wrap items-end gap-2">
                <x-ui.form-input wire:model="ageGroups" :label="__('program_templates.show.age_groups')" maxlength="300" class="min-w-52 flex-1" data-test="age-groups-input" />
                <x-ui.button type="submit" data-test="save-age-groups">{{ __('program_templates.show.save_age_groups') }}</x-ui.button>
            </form>
        @endif
        @error('ageGroups')
            <p class="text-sm font-semibold text-status-critical" role="alert" data-test="age-groups-error">{{ $message }}</p>
        @enderror
    </div>
</x-ui.panel>

<x-ui.panel :title="__('program_templates.show.supporting_files')" :count="count($chosenFileTypes)" data-test="program-template-supporting-files">
    <div class="flex flex-col gap-3 p-4">
        <p class="{{ $help }}">{{ __('program_templates.show.supporting_files_help') }}</p>

        @if ($this->fileTypeOptions->isEmpty())
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('program_templates.show.supporting_files_empty') }}</p>
        @else
            <div class="flex flex-wrap gap-2">
                @foreach ($this->fileTypeOptions as $fileType)
                    <label
                        wire:key="pt-file-type-{{ $fileType->id }}-{{ $checkboxRevision }}"
                        class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full border border-panel-border px-3 text-sm has-checked:border-primary has-checked:bg-secondary-soft has-checked:font-semibold dark:border-line dark:has-checked:border-brand dark:has-checked:bg-surface-2"
                    >
                        <input type="checkbox" class="size-4 shrink-0 accent-primary" @checked(in_array($fileType->id, $chosenFileTypes, true)) wire:click="toggleFileType({{ $fileType->id }})" data-test="toggle-file-type">
                        <span dir="auto">{{ $fileType->localizedName() }}</span>
                        @unless ($fileType->is_active)
                            <span class="type-meta text-secondary-medium dark:text-ink-muted" data-test="file-type-switched-off">{{ __('program_templates.show.supporting_files_switched_off') }}</span>
                        @endunless
                    </label>
                @endforeach
            </div>
        @endif
    </div>
</x-ui.panel>

<x-ui.panel :title="__('extra_fields.library.heading')" :count="$template->fields->count()" data-test="program-template-fields">
    <div class="flex flex-col gap-3 p-4">
        <p class="{{ $help }}">{{ __('extra_fields.library.help') }}</p>

        @forelse ($template->fields as $field)
            <div wire:key="pt-field-{{ $field->id }}" class="flex flex-wrap items-center gap-2 border-b border-panel-border pb-2 text-[15px] dark:border-line" data-program-template-field="{{ $field->id }}">
                <span class="min-w-40 flex-1 break-words" dir="auto">{{ $field->localizedLabel() }}</span>
                <span class="type-meta text-secondary-medium dark:text-ink-muted">{{ $field->type->label() }} · {{ $field->frequency->label() }}@if ($field->is_required) · {{ __('extra_fields.library.required') }}@endif</span>
                <x-ui.button wire:click="removeField({{ $field->id }})" wire:confirm="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" aria-label="{{ __('extra_fields.library.remove', ['label' => $field->localizedLabel()]) }}" data-test="remove-field">{{ __('extra_fields.library.remove_button') }}</x-ui.button>
            </div>
        @empty
            <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="program-template-fields-empty">{{ __('extra_fields.library.empty') }}</p>
        @endforelse

        <form wire:submit="addField" class="flex flex-col gap-3" data-test="add-field-form">
            <div class="flex flex-wrap gap-2">
                <x-ui.form-input wire:model="fieldLabelEn" :label="__('extra_fields.library.label_en')" maxlength="150" class="min-w-44 flex-1" data-test="field-label-en" />
                <x-ui.form-input wire:model="fieldLabelAr" :label="__('extra_fields.library.label_ar')" maxlength="150" class="min-w-44 flex-1" dir="rtl" data-test="field-label-ar" />
            </div>
            <div class="flex flex-wrap items-end gap-3 text-sm">
                <label class="flex flex-col gap-1">{{ __('extra_fields.library.type') }}
                    <select wire:model.live="fieldType" class="{{ $select }}" data-test="field-type">
                        @foreach (ExtraFieldType::cases() as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1">{{ __('extra_fields.library.frequency') }}
                    <select wire:model="fieldFrequency" class="{{ $select }}" data-test="field-frequency">
                        @foreach (NarrativeQuestionFrequency::cases() as $frequency)
                            <option value="{{ $frequency->value }}">{{ $frequency->label() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex min-h-10 items-center gap-2">
                    <input type="checkbox" wire:model="fieldRequired" class="size-5 shrink-0 accent-primary" data-test="field-required">
                    {{ __('extra_fields.library.required') }}
                </label>
            </div>
            @if ($fieldType === 'choice')
                <label class="flex flex-col gap-1 text-sm">{{ __('extra_fields.library.choices') }}
                    <textarea wire:model="fieldChoices" rows="3" dir="auto" class="rounded-lg border border-secondary-light bg-white px-2 py-1.5 dark:border-line-strong dark:bg-surface-2" data-test="field-choices"></textarea>
                </label>
                @error('fieldChoices')
                    <p class="text-sm font-semibold text-status-critical" role="alert" data-test="field-choices-error">{{ $message }}</p>
                @enderror
            @endif
            @error('fieldLabelAr')
                <p class="text-sm font-semibold text-status-critical" role="alert" data-test="field-error">{{ $message }}</p>
            @enderror
            <div>
                <x-ui.button type="submit" data-test="add-field">{{ __('extra_fields.library.add') }}</x-ui.button>
            </div>
        </form>
    </div>
</x-ui.panel>
