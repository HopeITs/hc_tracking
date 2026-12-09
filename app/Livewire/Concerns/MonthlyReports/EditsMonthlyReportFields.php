<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\MonthlyReports;

use App\Actions\MonthlyReports\SaveMonthlyReportFieldValues;
use App\Enums\ExtraFieldType;
use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFieldValue;
use App\Support\LatinDigits;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * The "Extra fields" section of monthly-reports/show: the fields the MEAL
 * Manager added to the template. A draft asks the template's current fields
 * (a quarter-end field once per proposal whose quarter ends this month) and
 * saves each when its input is left; a submitted or validated report lists the
 * values it kept. Requires ReadsMonthlyReport.
 *
 * @property-read MonthlyReport $report  #[Computed] report()
 * @property-read list<array{key: string, label: string, type: ExtraFieldType|null, options: list<string>, required: bool, quarter_end: bool, proposal: string|null, value: string|null, editable: bool}> $fieldBlocks  #[Computed] fieldBlocks()
 */
trait EditsMonthlyReportFields
{
    /**
     * Values as typed, by slot key (SaveMonthlyReportFieldValues::slotKey()).
     *
     * @var array<string, string>
     */
    public array $fieldValues = [];

    /**
     * What the section shows: a draft's asked slots with their saved value,
     * or the values a submitted report kept.
     *
     * @return list<array{key: string, label: string, type: ExtraFieldType|null, options: list<string>, required: bool, quarter_end: bool, proposal: string|null, value: string|null, editable: bool}>
     */
    #[Computed]
    public function fieldBlocks(): array
    {
        $report = $this->report;
        $stored = $report->fieldValues()->with(['field', 'proposal:id,name'])->orderBy('id')->get();

        if ($report->status !== MonthlyReportStatus::Draft) {
            return array_values($stored->filter(fn (MonthlyReportFieldValue $value): bool => filled($value->value))
                ->map(fn (MonthlyReportFieldValue $value): array => [
                    'key' => SaveMonthlyReportFieldValues::slotKey((int) $value->report_template_field_id, $value->proposal_id),
                    'label' => $value->field?->localizedLabel() ?? $value->label,
                    'type' => $value->field?->type,
                    'options' => [],
                    'required' => false,
                    'quarter_end' => $value->proposal_id !== null,
                    'proposal' => $value->proposal?->name,
                    'value' => $value->value,
                    'editable' => false,
                ])->all());
        }

        $byKey = $stored->keyBy(fn (MonthlyReportFieldValue $value): string => SaveMonthlyReportFieldValues::slotKey((int) $value->report_template_field_id, $value->proposal_id));
        $editable = $this->fillsNarrative();

        return array_values(SaveMonthlyReportFieldValues::slots($report)->map(fn (array $slot): array => [
            'key' => $slot['key'],
            'label' => $slot['field']->localizedLabel(),
            'type' => $slot['field']->type,
            'options' => $slot['field']->options ?? [],
            'required' => $slot['field']->is_required,
            'quarter_end' => $slot['proposal'] !== null,
            'proposal' => $slot['proposal']?->name,
            'value' => $byKey->get($slot['key'])?->value,
            'editable' => $editable,
        ])->all());
    }

    public function updatedFieldValues(mixed $value, ?string $key = null): void
    {
        foreach ($key === null ? array_keys($this->fieldValues) : [explode('.', $key)[0]] as $slotKey) {
            $this->saveFieldValue((string) $slotKey);
        }
    }

    /**
     * Fill the inputs from what is stored.
     */
    protected function seedFieldValues(): void
    {
        $this->fieldValues = [];

        foreach ($this->fieldBlocks as $block) {
            if ($block['editable']) {
                $this->fieldValues[$block['key']] = (string) ($block['value'] ?? '');
            }
        }
    }

    private function saveFieldValue(string $slotKey): void
    {
        $this->resetErrorBag('fieldValues.'.$slotKey);
        [$fieldId, $proposalId] = SaveMonthlyReportFieldValues::parseSlotKey($slotKey);
        $type = collect($this->fieldBlocks)->firstWhere('key', $slotKey)['type'] ?? null;

        if ($type === ExtraFieldType::Number && is_string($this->fieldValues[$slotKey] ?? null)) {
            $this->fieldValues[$slotKey] = trim(LatinDigits::of($this->fieldValues[$slotKey]));
        }

        try {
            app(SaveMonthlyReportFieldValues::class)->handle($this->report, MonthlyReportStatus::from($this->renderedStatus), [
                ['field_id' => $fieldId, 'proposal_id' => $proposalId, 'value' => $this->fieldValues[$slotKey] ?? null],
            ]);
        } catch (ValidationException $exception) {
            $messages = $exception->errors();

            if (isset($messages['status'])) {
                Flux::toast(variant: 'danger', text: (string) $messages['status'][0]);
                $this->refreshFields();

                return;
            }

            $this->addError('fieldValues.'.$slotKey, (string) collect($messages)->flatten()->first());

            return;
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: $this->report->status !== MonthlyReportStatus::Draft ? __('monthly_reports.locked') : __('monthly_reports.not_allowed'));
            $this->refreshFields();

            return;
        } catch (ModelNotFoundException) {
            $this->refreshFields();

            return;
        }

        unset($this->fieldBlocks);
    }

    private function refreshFields(): void
    {
        $this->forgetMonthlyReport();
        unset($this->fieldBlocks);
        $this->seedFieldValues();
    }
}
