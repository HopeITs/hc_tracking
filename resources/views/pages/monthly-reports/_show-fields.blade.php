{{-- The extra fields of the month on ⚡show.blade.php (Report Template Builder, Task 2.2): fields the MEAL Manager added to the template. A draft asks the template's current fields, a quarter-end one once per proposal whose quarter ends this month, and saves each when it is left; a required one blocks Submit. A submitted or validated report lists the values it kept. The section is absent when the template has no field. --}}
@php
    $fieldBlocks = $this->fieldBlocks;
    $mutedText = 'text-secondary-medium dark:text-ink-muted';
    $inputClass = 'w-full max-w-3xl rounded-md border border-secondary-light bg-white px-2 py-1.5 text-sm text-secondary-dark outline-none focus:border-secondary-medium focus:ring-2 focus:ring-secondary-light dark:border-field-line dark:bg-surface-2 dark:text-ink dark:focus:border-ink-muted';
@endphp

@if ($fieldBlocks !== [])
    <section aria-labelledby="monthly-report-fields-heading" class="flex flex-col gap-3" data-monthly-report-fields>
        <div>
            <h2 id="monthly-report-fields-heading" class="mrp-h2">{{ __('extra_fields.report.heading') }}</h2>
            @if (collect($fieldBlocks)->contains(fn (array $block): bool => $block['editable']))
                <p class="type-meta {{ $mutedText }}">{{ __('extra_fields.report.help') }}</p>
            @endif
        </div>

        <ol class="mrp-qa-list" role="list">
            @foreach ($fieldBlocks as $block)
                <li class="mrp-qa" wire:key="field-{{ $block['key'] }}" data-extra-field="{{ $block['key'] }}">
                    <div class="mrp-qa-head">
                        @if ($block['editable'])
                            <label for="field-{{ $block['key'] }}" class="mrp-qa-question" dir="auto">{{ $block['label'] }}</label>
                        @else
                            <p class="mrp-qa-question" dir="auto">{{ $block['label'] }}</p>
                        @endif
                        @if ($block['required'] && $block['editable'])
                            <span class="mrp-pill mrp-pill-none">{{ __('extra_fields.report.required') }}</span>
                        @endif
                        @if ($block['quarter_end'])
                            <span class="mrp-pill mrp-pill-none">{{ __('extra_fields.report.quarter_end') }}</span>
                        @endif
                        @if ($block['proposal'] !== null)
                            <span class="mrp-pill mrp-pill-none" dir="auto">{{ $block['proposal'] }}</span>
                        @endif
                    </div>

                    @if ($block['editable'])
                        @switch($block['type'])
                            @case(\App\Enums\ExtraFieldType::LongText)
                                <textarea id="field-{{ $block['key'] }}" rows="2" dir="auto" wire:model.live.blur="fieldValues.{{ $block['key'] }}" class="field-sizing-content min-h-16 {{ $inputClass }}"></textarea>
                                @break
                            @case(\App\Enums\ExtraFieldType::Number)
                                <input id="field-{{ $block['key'] }}" type="text" inputmode="decimal" dir="ltr" wire:model.live.blur="fieldValues.{{ $block['key'] }}" class="{{ $inputClass }}">
                                @break
                            @case(\App\Enums\ExtraFieldType::Date)
                                <input id="field-{{ $block['key'] }}" type="date" dir="ltr" wire:model.live.blur="fieldValues.{{ $block['key'] }}" class="{{ $inputClass }}">
                                @break
                            @case(\App\Enums\ExtraFieldType::YesNo)
                                <select id="field-{{ $block['key'] }}" wire:model.live="fieldValues.{{ $block['key'] }}" class="{{ $inputClass }}">
                                    <option value="">{{ __('extra_fields.report.choose') }}</option>
                                    <option value="yes">{{ __('extra_fields.report.yes') }}</option>
                                    <option value="no">{{ __('extra_fields.report.no') }}</option>
                                </select>
                                @break
                            @case(\App\Enums\ExtraFieldType::Choice)
                                <select id="field-{{ $block['key'] }}" wire:model.live="fieldValues.{{ $block['key'] }}" class="{{ $inputClass }}" dir="auto">
                                    <option value="">{{ __('extra_fields.report.choose') }}</option>
                                    @foreach ($block['options'] as $option)
                                        <option value="{{ $option }}">{{ $option }}</option>
                                    @endforeach
                                </select>
                                @break
                            @default
                                <input id="field-{{ $block['key'] }}" type="text" dir="auto" maxlength="2000" wire:model.live.blur="fieldValues.{{ $block['key'] }}" class="{{ $inputClass }}">
                        @endswitch
                        @error('fieldValues.'.$block['key'])
                            <p class="text-xs text-status-critical">{{ $message }}</p>
                        @enderror
                    @elseif (filled($block['value']))
                        <p class="mrp-qa-answer" dir="auto">{{ $block['type'] === \App\Enums\ExtraFieldType::YesNo ? __('extra_fields.report.'.$block['value']) : $block['value'] }}</p>
                    @else
                        <p class="text-sm {{ $mutedText }}">{{ __('extra_fields.report.no_answer') }}</p>
                    @endif
                </li>
            @endforeach
        </ol>
    </section>
@endif
