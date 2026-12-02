<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateChangeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * `status` carries a database default (`open`), so the definition leaves it
 * to the database (.ai/rules/seeders.md).
 *
 * @extends Factory<ReportTemplateChangeRequest>
 */
class ReportTemplateChangeRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_template_id' => ReportTemplate::factory(),
            'requested_by' => User::factory(),
            'body' => fake()->sentence(),
            'reason' => fake()->sentence(),
        ];
    }
}
