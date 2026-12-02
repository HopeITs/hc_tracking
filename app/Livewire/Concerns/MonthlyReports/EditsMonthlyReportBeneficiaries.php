<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\MonthlyReports;

use App\Actions\MonthlyReports\SaveMonthlyReportBeneficiaries;
use App\Enums\BeneficiaryKind;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use App\Support\Reporting\BeneficiaryLayout;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * The beneficiaries table of monthly-reports/show. Every figure is saved when
 * its input is left, one row at a time, through SaveMonthlyReportBeneficiaries;
 * a row is saved once male and female are both entered (a blank "with a
 * disability" counts as zero). A refused save puts the message on the field.
 *
 * Requires ReadsMonthlyReport and EditsMonthlyReportActivities.
 *
 * @property-read MonthlyReport $report  #[Computed] report()
 */
trait EditsMonthlyReportBeneficiaries
{
    /**
     * Row figures as typed: kind => age group position => male, female and
     * with_disability ('' while blank).
     *
     * @var array<string, array<int|string, array{male: int|string, female: int|string, with_disability: int|string}>>
     */
    public array $beneficiaries = [];

    /**
     * The rows of the report's table, in display order.
     *
     * @return list<array{kind: BeneficiaryKind, age_group: string|null, index: int}>
     */
    protected function beneficiaryRows(): array
    {
        return BeneficiaryLayout::rows(BeneficiaryLayout::forReport($this->report));
    }

    public function updatedBeneficiaries(mixed $value, ?string $key = null): void
    {
        [$kind, $index, $field] = array_pad(explode('.', (string) $key), 3, null);
        $row = collect($this->beneficiaryRows())->first(fn (array $candidate): bool => $candidate['kind']->value === $kind && (string) $candidate['index'] === (string) $index);

        if ($row === null || $field === null) {
            return;
        }

        $errorKey = "beneficiaries.{$kind}.{$index}";
        $this->resetErrorBag([$errorKey.'.male', $errorKey.'.female', $errorKey.'.with_disability']);
        $figures = $this->beneficiaries[$kind][$index] ?? [];
        $male = trim((string) ($figures['male'] ?? ''));
        $female = trim((string) ($figures['female'] ?? ''));
        $disability = trim((string) ($figures['with_disability'] ?? ''));

        if ($male === '' || $female === '') {
            $this->refuseClearedFigure($kind, $index, (string) $row['age_group'], $errorKey);

            return;
        }

        try {
            app(SaveMonthlyReportBeneficiaries::class)->handle($this->report, auth()->user(), [[
                'kind' => $kind,
                'age_group' => $row['age_group'],
                'male' => $male,
                'female' => $female,
                'with_disability' => $disability === '' ? 0 : $disability,
            ]]);
        } catch (ValidationException $exception) {
            $messages = $exception->errors();

            if (isset($messages['status'])) {
                Flux::toast(variant: 'danger', text: (string) $messages['status'][0]);
                $this->forgetMonthlyReport();
                $this->seedBeneficiaries();

                return;
            }

            foreach ($messages as $path => $texts) {
                $column = str_contains($path, 'with_disability') ? 'with_disability' : (str_contains($path, 'female') ? 'female' : 'male');
                $this->addError("{$errorKey}.{$column}", (string) $texts[0]);
            }

            return;
        } catch (AuthorizationException) {
            $this->refuseNarrativeSave();
            $this->seedBeneficiaries();

            return;
        }

        $this->forgetMonthlyReport();
    }

    /**
     * Male or female was cleared. On a row that is already saved the stored
     * figures stay, so put them back and say why; an unsaved row just waits.
     */
    private function refuseClearedFigure(string $kind, int|string $index, string $ageGroup, string $errorKey): void
    {
        $saved = MonthlyReportBeneficiary::query()
            ->where(['monthly_report_id' => $this->report->id, 'kind' => $kind, 'age_group' => $ageGroup])
            ->first();

        if ($saved === null) {
            return;
        }

        foreach (['male', 'female'] as $field) {
            if (trim((string) ($this->beneficiaries[$kind][$index][$field] ?? '')) === '') {
                $this->beneficiaries[$kind][$index][$field] = $saved->{$field};
                $this->addError("{$errorKey}.{$field}", __('monthly_reports.beneficiaries_enter_number'));
            }
        }
    }

    /**
     * Fill the inputs from what is stored.
     */
    protected function seedBeneficiaries(): void
    {
        $stored = $this->report->beneficiaries()->get()->keyBy(fn (MonthlyReportBeneficiary $row): string => $row->kind->value.'|'.$row->age_group);
        $this->beneficiaries = [];

        foreach ($this->beneficiaryRows() as $row) {
            $saved = $stored->get($row['kind']->value.'|'.$row['age_group']);
            $this->beneficiaries[$row['kind']->value][$row['index']] = [
                'male' => $saved->male ?? '',
                'female' => $saved->female ?? '',
                'with_disability' => $saved->with_disability ?? '',
            ];
        }
    }
}
