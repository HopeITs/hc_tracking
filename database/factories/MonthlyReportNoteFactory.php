<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MonthlyReport;
use App\Models\MonthlyReportNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonthlyReportNote>
 */
class MonthlyReportNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'user_id' => User::factory(),
            'body' => fake()->sentence(),
        ];
    }
}
