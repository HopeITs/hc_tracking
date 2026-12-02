<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFieldValue;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Support\ExtraFieldInput;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The MEAL Manager adds or edits an extra field of one report template. A new
 * field goes last in its frequency. Once a report holds a value for the
 * field, its type and frequency stay (the values would no longer fit). The
 * change reaches drafts only: a submitted report keeps the value and label it
 * stored. The program template is never written.
 */
final class SaveReportTemplateField
{
    /**
     * @param  array<string, mixed>  $data  label_en, label_ar, type, options (list), is_required, frequency
     *
     * @throws ModelNotFoundException<ReportTemplateField> when the field is not on this template
     * @throws ValidationException
     */
    public function handle(ReportTemplate $template, ?int $fieldId, array $data): ReportTemplateField
    {
        return DB::transaction(function () use ($template, $fieldId, $data): ReportTemplateField {
            Gate::authorize('manage', $template);

            $field = $fieldId === null
                ? new ReportTemplateField
                : $template->fields()->current()->whereKey($fieldId)->lockForUpdate()->firstOrFail();

            $validated = ExtraFieldInput::validate($data);
            $shapeChanged = ! $field->exists || $field->type->value !== $validated['type'] || $field->frequency->value !== $validated['frequency'];

            if ($field->exists && $shapeChanged && $field->values()->exists()) {
                throw ValidationException::withMessages(['type' => __('extra_fields.locked')]);
            }

            $field->fill($validated);

            if ($shapeChanged) {
                $field->forceFill(['sort_order' => $this->nextPosition($template, $validated['frequency'])]);
            }

            if (! $field->exists) {
                $field->forceFill(['report_template_id' => $template->id]);
            }

            $optionsChanged = $field->exists && $field->isDirty('options');
            $field->save();

            if ($optionsChanged) {
                $this->clearDraftValuesOutsideOptions($field);
            }

            return $field;
        });
    }

    /**
     * The changed flag of a save: whether handle() created the field or wrote
     * any of its columns. A save that changed nothing must notify nobody.
     */
    public static function changed(ReportTemplateField $field): bool
    {
        return $field->wasRecentlyCreated || $field->wasChanged();
    }

    /**
     * A choice that was dropped no longer fits the draft values holding it:
     * clear them. Submitted and validated reports keep what they stored.
     */
    private function clearDraftValuesOutsideOptions(ReportTemplateField $field): void
    {
        MonthlyReportFieldValue::query()
            ->where('report_template_field_id', $field->id)
            ->whereNotNull('value')
            ->whereNotIn('value', $field->options ?? [])
            ->whereIn('monthly_report_id', MonthlyReport::query()->where('status', MonthlyReportStatus::Draft->value)->select('id'))
            ->update(['value' => null]);
    }

    /**
     * The position after the last current field of the frequency, with that
     * frequency's rows locked in ascending id order.
     */
    private function nextPosition(ReportTemplate $template, string $frequency): int
    {
        return (int) $template->fields()->current()->where('frequency', $frequency)->orderBy('id')->lockForUpdate()->pluck('sort_order')->max() + 1;
    }
}
