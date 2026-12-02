<?php

namespace Database\Factories;

use App\Enums\BeneficiaryKind;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonthlyReportBeneficiary>
 */
class MonthlyReportBeneficiaryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'kind' => BeneficiaryKind::Completed,
            'age_group' => '',
            'male' => 1,
            'female' => 1,
            'with_disability' => 0,
        ];
    }
}
