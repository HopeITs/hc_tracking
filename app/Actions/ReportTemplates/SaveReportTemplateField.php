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
 * stored, and a draft's stored label follows the new Arabic label. The
 * program template is never written.
 *
 * `$expectedVersion` is the field's versionOf() as the editor read it; any
 * other value is stale, so an edit made meanwhile in another tab is never
 * silently overwritten, even within the same second (`updated_at` keeps
 * whole seconds only).
 */
final class SaveReportTemplateField
{
    /**
     * @param  array<string, mixed>  $data  label_en, label_ar, type, options (list), is_required, frequency
     * @param  string|null  $expectedVersion  the field's versionOf() as the editor read it; null skips the check
     *
     * @throws ModelNotFoundException<ReportTemplateField> when the field is not on this template
     * @throws ValidationException
     */
    public function handle(ReportTemplate $template, ?int $fieldId, array $data, ?string $expectedVersion = null): ReportTemplateField
    {
        return DB::transaction(function () use ($template, $fieldId, $data, $expectedVersion): ReportTemplateField {
            Gate::authorize('manage', $template);

            $field = $fieldId === null
                ? new ReportTemplateField
                : $template->fields()->current()->whereKey($fieldId)->lockForUpdate()->firstOrFail();

            if ($field->exists && $expectedVersion !== null && ! hash_equals(self::versionOf($field), $expectedVersion)) {
                throw ValidationException::withMessages(['field' => __('extra_fields.stale')]);
            }

            $validated = ExtraFieldInput::validate($data);
            $shapeChanged = ! $field->exists || $field->type->value !== $validated['type'] || $field->frequency->value !== $validated['frequency'];

            if (self::shapeLocked($field, $validated)) {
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
            $labelChanged = $field->exists && $field->isDirty('label_ar');
            $field->save();

            if ($optionsChanged) {
                $this->clearDraftValuesOutsideOptions($field);
            }

            if ($labelChanged) {
                $this->relabelDraftValues($field);
            }

            return $field;
        });
    }

    /**
     * Whether the edit changes the type or frequency of a field a report
     * already holds a value for: refused, since the values would no longer
     * fit. The page asks this before its confirm dialog opens.
     *
     * @param  array{type: string, frequency: string}  $validated
     */
    public static function shapeLocked(ReportTemplateField $field, array $validated): bool
    {
        return $field->exists
            && ($field->type->value !== $validated['type'] || $field->frequency->value !== $validated['frequency'])
            && $field->values()->exists();
    }

    /**
     * The field as the form edits it, with its `updated_at`: what an editor
     * sends back to prove nobody changed the field since it was read.
     */
    public static function versionOf(ReportTemplateField $field): string
    {
        return sha1((string) json_encode([
            $field->updated_at?->format('Y-m-d H:i:s'),
            $field->label_en,
            $field->label_ar,
            $field->type->value,
            $field->frequency->value,
            (bool) $field->is_required,
            $field->options ?? [],
        ]));
    }

    /**
     * A draft stores the field's label with its value (shown once the report
     * is sent): follow the new wording. Submitted and validated reports keep
     * the label they were sent with.
     */
    private function relabelDraftValues(ReportTemplateField $field): void
    {
        MonthlyReportFieldValue::query()
            ->where('report_template_field_id', $field->id)
            ->whereIn('monthly_report_id', MonthlyReport::query()->where('status', MonthlyReportStatus::Draft->value)->select('id'))
            ->update(['label' => $field->label_ar]);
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
