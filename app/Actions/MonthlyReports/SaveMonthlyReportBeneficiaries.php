<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\BeneficiaryKind;
use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use App\Models\User;
use App\Support\MonthlyReportGuard;
use App\Support\Reporting\BeneficiaryLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Save rows of the beneficiaries table of a draft: how many people of a
 * kind (and age group) were male and female, and how many of them have a
 * disability. The preparers fill a draft; a submitted report is read only.
 * The report's layout (people reached row, age groups) is snapshotted from
 * its template at the first save. Rows not named are left as they are;
 * one invalid row rejects the whole batch. A row without an age split stores
 * an empty age group (not NULL, so the unique key holds).
 */
final class SaveMonthlyReportBeneficiaries
{
    /**
     * @param  list<array{kind: string, age_group: ?string, male: int|string, female: int|string, with_disability: int|string}>  $rows
     *
     * @throws ValidationException
     */
    public function handle(MonthlyReport $report, User $by, array $rows): void
    {
        DB::transaction(function () use ($report, $by, $rows): void {
            $locked = MonthlyReportGuard::lock($report, MonthlyReportStatus::Draft, 'update');
            $layout = BeneficiaryLayout::forReport($locked);
            $valid = array_map(fn (array $row): string => $row['kind']->value.'|'.$row['age_group'], BeneficiaryLayout::rows($layout));

            $validated = $this->validate($rows, $valid);

            if ($locked->beneficiary_layout === null) {
                $locked->forceFill(['beneficiary_layout' => $layout]);
            }

            if ($locked->prepared_by === null) {
                $locked->forceFill(['prepared_by' => $by->id]);
            }

            $locked->save();

            foreach ($validated as $row) {
                MonthlyReportBeneficiary::query()->updateOrCreate(
                    ['monthly_report_id' => $locked->id, 'kind' => $row['kind'], 'age_group' => (string) $row['age_group']],
                    ['male' => $row['male'], 'female' => $row['female'], 'with_disability' => $row['with_disability']],
                );
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $valid  the "kind|age group" pairs of the report's layout
     * @return list<array{kind: string, age_group: string, male: int, female: int, with_disability: int}>
     *
     * @throws ValidationException
     */
    private function validate(array $rows, array $valid): array
    {
        $validator = Validator::make(
            ['rows' => $rows],
            [
                'rows' => ['array'],
                'rows.*.kind' => ['required', Rule::in(BeneficiaryKind::values())],
                'rows.*.age_group' => ['nullable', 'string', 'max:20'],
                'rows.*.male' => ['required', 'integer', 'min:0', 'max:100000000'],
                'rows.*.female' => ['required', 'integer', 'min:0', 'max:100000000'],
                'rows.*.with_disability' => ['required', 'integer', 'min:0', 'max:100000000'],
            ],
            [
                'rows.*.male.*' => __('monthly_reports.beneficiaries_whole_number'),
                'rows.*.female.*' => __('monthly_reports.beneficiaries_whole_number'),
                'rows.*.with_disability.*' => __('monthly_reports.beneficiaries_whole_number'),
            ],
        );

        $validator->after(function ($validator) use ($rows, $valid): void {
            foreach ($rows as $index => $row) {
                if (! in_array(($row['kind'] ?? '').'|'.($row['age_group'] ?? ''), $valid, true)) {
                    $validator->errors()->add("rows.{$index}.kind", __('monthly_reports.beneficiaries_row_unknown'));

                    continue;
                }

                if ((int) ($row['with_disability'] ?? 0) > (int) ($row['male'] ?? 0) + (int) ($row['female'] ?? 0)) {
                    $validator->errors()->add("rows.{$index}.with_disability", __('monthly_reports.beneficiaries_disability_over_total'));
                }
            }
        });

        /** @var array{rows: list<array{kind: string, age_group: ?string, male: int|string, female: int|string, with_disability: int|string}>} $data */
        $data = $validator->validate();

        return array_map(fn (array $row): array => [
            'kind' => $row['kind'],
            'age_group' => (string) ($row['age_group'] ?? ''),
            'male' => (int) $row['male'],
            'female' => (int) $row['female'],
            'with_disability' => (int) $row['with_disability'],
        ], $data['rows']);
    }
}
