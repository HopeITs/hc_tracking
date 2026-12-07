<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReportTemplate;
use App\Models\ReportTemplateWatcher;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * `can_comment` carries a database default, so the definition leaves it to
 * the database (.ai/rules/seeders.md); use `commenter()` for one who comments.
 *
 * @extends Factory<ReportTemplateWatcher>
 */
class ReportTemplateWatcherFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_template_id' => ReportTemplate::factory(),
            'user_id' => User::factory(),
        ];
    }

    public function commenter(): static
    {
        return $this->state(['can_comment' => true]);
    }
}
