<?php

namespace Database\Factories;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Models\ReportTemplate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonthlyReport>
 */
class MonthlyReportFactory extends Factory
{
    /**
     * Define the model's default state: a draft for the current month.
     * `status` is left to the column default. A report sits on a template of
     * its own place, carried by a proposal (Y-18).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_template_id' => fn (): int => ReportTemplate::factory()->create()->id,
            'period' => now()->startOfMonth()->toDateString(),
        ];
    }

    /**
     * A report the manager submitted at the end of its month.
     *
     * Derived columns are per-attribute closures so they follow the period
     * passed to create() (.ai/rules/factories.md).
     */
    public function submitted(): static
    {
        return $this->state([
            'status' => MonthlyReportStatus::Submitted,
            'submitted_at' => fn (array $attributes): string => CarbonImmutable::parse($attributes['period'])->endOfMonth()->toDateTimeString(),
            'submitted_by' => User::factory(),
        ]);
    }

    /**
     * A report MEAL validated after it was submitted.
     */
    public function validated(): static
    {
        return $this->submitted()->state([
            'status' => MonthlyReportStatus::Validated,
            'validated_at' => fn (array $attributes): string => CarbonImmutable::parse($attributes['period'])->endOfMonth()->addDays(3)->toDateTimeString(),
            'validated_by' => User::factory(),
        ]);
    }
}
