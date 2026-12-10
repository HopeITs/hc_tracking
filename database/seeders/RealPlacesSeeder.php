<?php

namespace Database\Seeders;

use App\Support\ProgramImport;
use Illuminate\Database\Seeder;

/**
 * The organisation's real places (Y-18: it used to write `projects`).
 *
 * It holds the list as data and imports the programs; the location rows are
 * written by RealProposalsSeeder, one per proposal that funds a place. A
 * place follows its proposal's period (spec 2026-12-09), so the list keeps no
 * dates of its own beyond the day a closed place stopped, and no description
 * (the proposal has its own).
 *
 * Real programme data (actual HR city/program ids), not demo data. It runs
 * with every other real seeder, in dependency order, via RealDataSeeder, or
 * on its own:
 *
 *     php artisan db:seed --class=RealPlacesSeeder
 *
 * `city_id` and `program_id` are real HR ids, not demo ones — see the HR
 * note in .ai/rules/models.md. `ProgramImport` brings the programs over from
 * HR first so the local FK on `program_id` is satisfiable.
 */
class RealPlacesSeeder extends Seeder
{
    public function run(): void
    {
        app(ProgramImport::class)->apply();

        // Y-18: nothing else is written here. The list below is the places'
        // data; RealProposalsSeeder turns each entry into a location row of
        // every proposal that funds it.
    }

    /**
     * The places, by the name the organisation's list gives them. Each one
     * was delivering (the list's "active"); the two that closed carry the
     * day they stopped.
     *
     * @return array<int, array<string, mixed>>
     */
    public function places(): array
    {
        return [
            [
                'name' => 'Micro Projects Aleppo',
                'target_beneficiaries' => 800,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 2,
            ],
            [
                'name' => 'Micro Projects Damascus',
                'target_beneficiaries' => 700,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 4,
                'program_id' => 2,
            ],
            [
                'name' => 'Micro Projects Homs',
                'target_beneficiaries' => 650,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 3,
                'program_id' => 2,
            ],
            [
                'name' => 'Micro Projects Latakia',
                'target_beneficiaries' => 350,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 5,
                'program_id' => 2,
            ],
            [
                'name' => 'Micro Projects Al-Wadi',
                'target_beneficiaries' => 200,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 17,
                'program_id' => 2,
            ],
            [
                'name' => 'Micro Projects Idlib',
                'target_beneficiaries' => 50,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 14,
                'program_id' => 2,
            ],
            [
                'name' => 'Micro Projects Banyas',
                'target_beneficiaries' => 50,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 6,
                'program_id' => 2,
            ],
            [
                'name' => 'Family to Family Aleppo',
                'target_beneficiaries' => 3200,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 4,
            ],
            [
                'name' => 'DISC Aleppo',
                'target_beneficiaries' => 600,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 7,
            ],
            [
                'name' => 'DISC Damascus',
                'target_beneficiaries' => 500,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 4,
                'program_id' => 7,
            ],
            [
                'name' => 'DISC Homs',
                'target_beneficiaries' => 400,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 3,
                'program_id' => 7,
            ],
            [
                'name' => 'DISC Villages',
                'stopped_on' => '2025-07-31',
                'target_beneficiaries' => 150,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 4,
                'program_id' => 7,
            ],
            [
                'name' => 'Study Zone Aleppo',
                'target_beneficiaries' => 7000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 8,
            ],
            [
                'name' => 'Study Zone Damascus',
                'target_beneficiaries' => 6000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 4,
                'program_id' => 8,
            ],
            [
                'name' => 'Study Zone Homs',
                'target_beneficiaries' => 5000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 3,
                'program_id' => 8,
            ],
            [
                'name' => 'Study Zone Latakia',
                'target_beneficiaries' => 5000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 5,
                'program_id' => 8,
            ],
            [
                'name' => 'Study Zone Tartus',
                'target_beneficiaries' => 2000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 6,
                'program_id' => 8,
            ],
            [
                'name' => 'Study Zone Al-Wadi',
                'target_beneficiaries' => 2000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 17,
                'program_id' => 8,
            ],
            [
                'name' => 'Children University Aleppo',
                'target_beneficiaries' => 600,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 10,
            ],
            [
                'name' => 'Children University Homs',
                'target_beneficiaries' => 400,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 3,
                'program_id' => 10,
            ],
            [
                'name' => 'LEAP Aleppo',
                'target_beneficiaries' => 60,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 13,
            ],
            [
                'name' => 'LEAP Homs',
                'target_beneficiaries' => 40,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 3,
                'program_id' => 13,
            ],
            [
                'name' => 'School to School Aleppo',
                'target_beneficiaries' => 5000,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 6,
            ],
            [
                'name' => 'Al-Wadi Training Center',
                'target_beneficiaries' => 300,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 17,
                'program_id' => 1,
            ],
            [
                'name' => 'Science Zone Aleppo',
                'target_beneficiaries' => 400,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 7,
            ],
            [
                'name' => 'Science Zone Homs',
                'target_beneficiaries' => 350,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 3,
                'program_id' => 7,
            ],
            [
                'name' => 'Houses & Facility Rehabilitation',
                'target_beneficiaries' => 720,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 2,
                'program_id' => 3,
            ],
            [
                'name' => 'Emergency Response Latakia',
                'stopped_on' => '2025-06-30',
                'target_beneficiaries' => 1875,
                'target_men' => null,
                'target_women' => null,
                'target_boys' => null,
                'target_girls' => null,
                'city_id' => 5,
                'program_id' => 3,
            ],
        ];
    }
}
