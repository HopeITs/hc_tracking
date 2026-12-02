{{--
    One extra field as the center sees it in the preview: its label, a marker
    when required and a disabled input of its type. Nothing typed is saved.
    Expects $field (ReportTemplateField).
--}}
@php
    $label = $field->localizedLabel();
    $control = 'max-w-xs rounded-lg border border-secondary-light bg-secondary-soft/40 px-3 py-2 text-sm dark:border-line-strong dark:bg-surface-2';
@endphp

<div class="flex flex-col gap-1" wire:key="preview-field-{{ $field->id }}" data-preview-field="{{ $field->id }}">
    <span class="text-sm font-semibold" dir="auto">{{ $label }}@if ($field->is_required) <span class="text-status-critical" aria-hidden="true">*</span><span class="sr-only"> {{ __('extra_fields.report.required') }}</span>@endif</span>
    @if ($field->type === \App\Enums\ExtraFieldType::LongText)
        <textarea rows="2" disabled class="{{ $control }}" aria-label="{{ $label }}"></textarea>
    @elseif ($field->type === \App\Enums\ExtraFieldType::Choice || $field->type === \App\Enums\ExtraFieldType::YesNo)
        <select disabled class="{{ $control }}" aria-label="{{ $label }}">
            <option>{{ __('extra_fields.report.choose') }}</option>
            @foreach ($field->type === \App\Enums\ExtraFieldType::YesNo ? [__('extra_fields.report.yes'), __('extra_fields.report.no')] : ($field->options ?? []) as $option)
                <option>{{ $option }}</option>
            @endforeach
        </select>
    @else
        <input type="{{ $field->type === \App\Enums\ExtraFieldType::Number ? 'number' : ($field->type === \App\Enums\ExtraFieldType::Date ? 'date' : 'text') }}" disabled class="{{ $control }}" aria-label="{{ $label }}">
    @endif
</div>
