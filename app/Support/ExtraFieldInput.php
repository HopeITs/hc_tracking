<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ExtraFieldType;
use App\Enums\NarrativeQuestionFrequency;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates what the MEAL Manager types for an extra field of a report
 * template or a program template: a label (at least one language, the other
 * copies it), a type, the choices of a Choice field (at least two), when it
 * is asked and whether it is required.
 */
final class ExtraFieldInput
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{label_en: string, label_ar: string, type: string, options: list<string>|null, is_required: bool, frequency: string}
     *
     * @throws ValidationException
     */
    public static function validate(array $input): array
    {
        $trimmed = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        $choices = [];

        foreach ((array) ($input['options'] ?? []) as $option) {
            if ($trimmed($option) !== null) {
                $choices[] = $trimmed($option);
            }
        }

        $choices = array_values(array_unique($choices));
        $type = $trimmed($input['type'] ?? null);
        $labelEn = $trimmed($input['label_en'] ?? null);
        $labelAr = $trimmed($input['label_ar'] ?? null);

        $validated = Validator::make(
            [
                'label_en' => $labelEn,
                'label_ar' => $labelAr,
                'label' => $labelEn ?? $labelAr,
                'type' => $type,
                'options' => $choices,
                'is_required' => filter_var($input['is_required'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'frequency' => $trimmed($input['frequency'] ?? null) ?? NarrativeQuestionFrequency::Monthly->value,
            ],
            [
                'label' => ['required'],
                'label_en' => ['nullable', 'string', 'max:150'],
                'label_ar' => ['nullable', 'string', 'max:150'],
                'type' => ['required', 'string', Rule::in(ExtraFieldType::values())],
                'options' => $type === ExtraFieldType::Choice->value ? ['array', 'min:2'] : ['array'],
                'options.*' => ['string', 'max:150'],
                'is_required' => ['boolean'],
                'frequency' => ['required', 'string', Rule::in(NarrativeQuestionFrequency::values())],
            ],
            [
                'label.required' => __('extra_fields.label_required'),
                'label_en.max' => __('extra_fields.label_too_long'),
                'label_ar.max' => __('extra_fields.label_too_long'),
                'type.required' => __('extra_fields.choose_type'),
                'type.in' => __('extra_fields.choose_type'),
                'options.min' => __('extra_fields.choices_needed'),
                'options.*.max' => __('extra_fields.choice_too_long'),
                'frequency.required' => __('extra_fields.choose_frequency'),
                'frequency.in' => __('extra_fields.choose_frequency'),
            ],
        )->after(function ($validator): void {
            if ($validator->errors()->has('label')) {
                $validator->errors()->add('label_ar', $validator->errors()->first('label'));
            }
        })->validate();

        return [
            'label_en' => (string) ($validated['label_en'] ?? $validated['label_ar']),
            'label_ar' => (string) ($validated['label_ar'] ?? $validated['label_en']),
            'type' => $validated['type'],
            'options' => $validated['type'] === ExtraFieldType::Choice->value ? $validated['options'] : null,
            'is_required' => (bool) $validated['is_required'],
            'frequency' => $validated['frequency'],
        ];
    }
}
