<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ExtraFieldType;
use App\Models\ProgramTemplate;
use App\Models\ProgramTemplateField;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProgramTemplateField>
 */
class ProgramTemplateFieldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'program_template_id' => ProgramTemplate::factory(),
            'label_en' => 'Program field '.$number,
            'label_ar' => 'حقل البرنامج '.$number,
            'type' => ExtraFieldType::ShortText,
        ];
    }
}
