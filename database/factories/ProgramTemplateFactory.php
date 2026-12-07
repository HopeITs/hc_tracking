<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Program;
use App\Models\ProgramTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * `has_unapplied_changes` carries a database default, so the definition
 * leaves it to the database (.ai/rules/seeders.md).
 *
 * @extends Factory<ProgramTemplate>
 */
class ProgramTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'program_id' => Program::factory(),
            'name' => 'Standard '.fake()->unique()->numberBetween(1, 99999),
        ];
    }
}
