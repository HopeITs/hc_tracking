<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\DefaultProgramTemplates;
use Illuminate\Database\Seeder;

/**
 * The Library's standard program templates, one per active program, from its
 * framework indicators and the question bank. Runs after the programs and the
 * bank are seeded. Query builder only, so it is idempotent and records no
 * activity (DatabaseSeeder also wraps it in Activity::withoutRecording).
 */
class ProgramTemplateSeeder extends Seeder
{
    public function run(): void
    {
        DefaultProgramTemplates::ensure();
    }
}
