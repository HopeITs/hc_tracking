<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ExtraFieldType;
use App\Enums\NarrativeQuestionFrequency;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * `is_required`, `frequency` and `sort_order` carry database defaults, so the
 * definition leaves them to the database (.ai/rules/seeders.md).
 *
 * @extends Factory<ReportTemplateField>
 */
class ReportTemplateFieldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'report_template_id' => ReportTemplate::factory(),
            'label_en' => 'Extra field '.$number,
            'label_ar' => 'حقل إضافي '.$number,
            'type' => ExtraFieldType::ShortText,
        ];
    }

    public function required(): static
    {
        return $this->state(['is_required' => true]);
    }

    public function quarterEnd(): static
    {
        return $this->state(['frequency' => NarrativeQuestionFrequency::QuarterEnd]);
    }

    public function number(): static
    {
        return $this->state(['type' => ExtraFieldType::Number]);
    }

    public function removedFrom(string $month): static
    {
        return $this->state(['removed_from' => $month]);
    }
}
