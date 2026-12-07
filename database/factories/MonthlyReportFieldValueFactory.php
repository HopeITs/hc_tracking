<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MonthlyReport;
use App\Models\MonthlyReportFieldValue;
use App\Models\ReportTemplateField;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonthlyReportFieldValue>
 */
class MonthlyReportFieldValueFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'report_template_field_id' => ReportTemplateField::factory(),
            'label' => 'Extra field',
            'value' => fake()->word(),
        ];
    }
}
