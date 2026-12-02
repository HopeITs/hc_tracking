<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\ExtraFieldType;
use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFieldValue;
use App\Models\Proposal;
use App\Models\ReportTemplateField;
use App\Support\MonthlyReportGuard;
use App\Support\Reporting\QuarterEnds;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Save the extra-field values of a draft report. Each value names a field the
 * template still asks (never one removed from it) and, for a quarter-end
 * field, a proposal whose quarter ends in the report's month; any other pair
 * rejects the whole batch. A value is checked against the field's type, and a
 * blank one is stored empty. The preparer writes while the report is a draft;
 * a submitted or validated report is read only.
 */
final class SaveMonthlyReportFieldValues
{
    /**
     * @param  list<array{field_id: int, proposal_id?: int|null, value: ?string}>  $values
     */
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus, array $values): MonthlyReport
    {
        return DB::transaction(function () use ($report, $expectedStatus, $values): MonthlyReport {
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'update');

            $keys = array_map(fn (array $value): string => self::slotKey((int) $value['field_id'], isset($value['proposal_id']) ? (int) $value['proposal_id'] : null), $values);

            if (count(array_unique($keys)) !== count($keys)) {
                throw ValidationException::withMessages(['values.0.field_id' => __('validation.distinct', ['attribute' => 'field id'])]);
            }

            $slots = self::slots($locked)->keyBy('key');
            $missing = array_values(array_diff($keys, $slots->keys()->all()));

            if ($missing !== []) {
                throw (new ModelNotFoundException)->setModel(ReportTemplateField::class, $missing);
            }

            $errors = [];
            $texts = [];

            foreach ($values as $index => $value) {
                $text = trim((string) ($value['value'] ?? ''));
                $problem = $text === '' ? null : self::problemWith($slots->get($keys[$index])['field'], $text);

                if ($problem !== null) {
                    $errors["values.{$index}.value"] = $problem;
                }

                $texts[$index] = $text;
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($values as $index => $value) {
                $slot = $slots->get($keys[$index]);

                MonthlyReportFieldValue::query()->updateOrCreate(
                    [
                        'monthly_report_id' => $locked->id,
                        'report_template_field_id' => $slot['field']->id,
                        'proposal_id' => $slot['proposal']?->id,
                    ],
                    ['label' => $slot['field']->label_ar, 'value' => $texts[$index] === '' ? null : $texts[$index]],
                );
            }

            return $locked;
        });
    }

    /**
     * What the draft asks this month, in MEAL's order: a monthly field once
     * (no proposal), a quarter-end field once per proposal whose quarter ends
     * in the month. A removed field (`removed_from` set) is left out whatever
     * the draft's month; only submitted reports keep its stored value. `key`
     * is slotKey().
     *
     * @return Collection<int, array{key: string, field: ReportTemplateField, proposal: Proposal|null}>
     */
    public static function slots(MonthlyReport $report): Collection
    {
        $month = CarbonImmutable::parse($report->period)->startOfMonth();
        $fields = ReportTemplateField::query()->where('report_template_id', $report->report_template_id)->current()->ordered()->get();
        $slots = new Collection;

        if ($fields->isEmpty()) {
            return $slots;
        }

        $ending = $fields->contains(fn (ReportTemplateField $field): bool => $field->frequency === NarrativeQuestionFrequency::QuarterEnd)
            ? QuarterEnds::proposalsEndingIn($report->template, $month)
            : new \Illuminate\Database\Eloquent\Collection;

        foreach ($fields as $field) {
            $proposals = $field->frequency === NarrativeQuestionFrequency::Monthly ? [null] : $ending->all();

            foreach ($proposals as $proposal) {
                $slots->push(['key' => self::slotKey($field->id, $proposal?->id), 'field' => $field, 'proposal' => $proposal]);
            }
        }

        return $slots;
    }

    /**
     * Whether every required field of the draft holds a value, or the
     * ValidationException Submit shows.
     *
     * @throws ValidationException
     */
    public static function ensureRequiredFilled(MonthlyReport $report): void
    {
        $required = self::slots($report)->filter(fn (array $slot): bool => $slot['field']->is_required);

        if ($required->isEmpty()) {
            return;
        }

        $written = $report->fieldValues()->get(['report_template_field_id', 'proposal_id', 'value'])
            ->filter(fn (MonthlyReportFieldValue $value): bool => filled($value->value))
            ->map(fn (MonthlyReportFieldValue $value): string => self::slotKey((int) $value->report_template_field_id, $value->proposal_id))
            ->all();

        if ($required->contains(fn (array $slot): bool => ! in_array($slot['key'], $written, true))) {
            throw ValidationException::withMessages(['fields' => __('extra_fields.required_missing')]);
        }
    }

    /**
     * The key of one slot: the field id, with `-{proposal id}` for a
     * quarter-end value. Also the page's `fieldValues.{key}` input.
     */
    public static function slotKey(int $fieldId, ?int $proposalId): string
    {
        return $proposalId === null ? (string) $fieldId : $fieldId.'-'.$proposalId;
    }

    /**
     * The field id and proposal id a slotKey() names.
     *
     * @return array{0: int, 1: int|null}
     */
    public static function parseSlotKey(string $key): array
    {
        [$fieldId, $proposalId] = array_pad(explode('-', $key, 2), 2, null);

        return [(int) $fieldId, $proposalId === null ? null : (int) $proposalId];
    }

    /**
     * Why a non-blank value does not fit the field, or null.
     */
    private static function problemWith(ReportTemplateField $field, string $text): ?string
    {
        if (mb_strlen($text) > 2000) {
            return (string) __('extra_fields.value_too_long');
        }

        return match ($field->type) {
            ExtraFieldType::Number => is_numeric($text) ? null : (string) __('extra_fields.value_number'),
            ExtraFieldType::Date => self::isDate($text) ? null : (string) __('extra_fields.value_date'),
            ExtraFieldType::YesNo => in_array($text, ['yes', 'no'], true) ? null : (string) __('extra_fields.value_yes_no'),
            ExtraFieldType::Choice => in_array($text, $field->options ?? [], true) ? null : (string) __('extra_fields.value_choice'),
            default => null,
        };
    }

    private static function isDate(string $text): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text;
    }
}
