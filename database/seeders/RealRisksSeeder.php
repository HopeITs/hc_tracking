<?php

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\ProposalLocation;
use App\Models\Risk;
use Database\Seeders\Concerns\ResolvesRealPlaces;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The organisation's real risks of its places.
 *
 * Deliberately NOT wired into DatabaseSeeder::run() — this is real
 * programme data, not demo data every fresh dev/test database should get.
 * Depends on RealPlacesSeeder and RealProposalsSeeder having already run,
 * since places are resolved by name rather than a hardcoded id (ids depend
 * on insertion order). Run it explicitly:
 *
 *     php artisan db:seed --class=RealRisksSeeder
 *
 * or with every other real seeder, in dependency order, via RealDataSeeder.
 *
 * `firstOrCreate` on name + proposal_location_id makes re-running it a no-op for
 * risks already inserted. Runs with activity recording off, same as
 * DatabaseSeeder — see .ai/rules/database-seeders.md.
 */
class RealRisksSeeder extends Seeder
{
    use ResolvesRealPlaces;

    public function run(): void
    {
        Activity::withoutRecording(function (): void {
            foreach ($this->risks() as $risk) {
                $rowId = $this->realRowId($risk['place']);

                if ($rowId === null) {
                    throw new RuntimeException("Unknown place \"{$risk['place']}\" — run RealProposalsSeeder first.");
                }

                Risk::query()->firstOrCreate(
                    ['name' => $risk['name'], 'proposal_location_id' => $rowId],
                    [
                        'proposal_id' => ProposalLocation::query()->whereKey($rowId)->value('proposal_id'),
                        'impact' => $risk['impact'],
                        'happened' => $risk['happened'],
                        'solution' => $risk['solution'],
                    ],
                );
            }
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function risks(): array
    {
        return [
            [
                'place' => 'LEAP Aleppo',
                'impact' => 'high',
                'name' => 'Urban security escalations and checkpoints disrupting youth movement and in-person sessions',
                'happened' => true,
                'solution' => 'Adjusted session timings, adopted a condensed 3-day weekly module format, and arranged secure group transportation during tense periods.',
            ],
            [
                'place' => 'LEAP Aleppo',
                'impact' => 'medium',
                'name' => 'Heavy academic schedules and university examination conflicts reducing participant attendance',
                'happened' => true,
                'solution' => 'Coordinated flexible coaching schedules around university midterm and final exam calendars, providing catch-up mentorship sessions.',
            ],
            [
                'place' => 'LEAP Aleppo',
                'impact' => 'medium',
                'name' => 'Psychological distress and emotional burnout among youth due to protracted economic hardship',
                'happened' => true,
                'solution' => 'Integrated dedicated psychosocial support, spiritual accompaniment, and retreat days led by certified counselors into the curriculum.',
            ],
            [
                'place' => 'Family to Family Aleppo',
                'impact' => 'high',
                'name' => 'Rapid local currency depreciation and market inflation eroding purchasing power of cash grants',
                'happened' => true,
                'solution' => 'Conducted bi-monthly market price monitoring and adjusted cash transfer values in coordination with donor and cash working group standards.',
            ],
            [
                'place' => 'Family to Family Aleppo',
                'impact' => 'high',
                'name' => 'Banking liquidity bottlenecks and cash withdrawal delays at financial service providers',
                'happened' => true,
                'solution' => 'Diversified disbursement tranches across multiple verified local money transfer agents and staggered payout schedules.',
            ],
            [
                'place' => 'Micro Projects Aleppo',
                'impact' => 'high',
                'name' => 'Severe electricity outages disrupting small workshop and artisanal production',
                'happened' => true,
                'solution' => 'Budgeted solar power systems and generator co-financing within business equipment grants for energy-dependent micro-enterprises.',
            ],
            [
                'place' => 'Micro Projects Homs',
                'impact' => 'medium',
                'name' => 'Price spikes in raw materials and machinery imports between proposal budget and procurement',
                'happened' => true,
                'solution' => 'Fast-tracked procurement committees upon grant approval and encouraged local sourcing of equipment and inventory.',
            ],
            [
                'place' => 'Micro Projects Damascus',
                'impact' => 'medium',
                'name' => 'New business default or closure due to weak bookkeeping and marketing skills',
                'happened' => true,
                'solution' => 'Mandated 30 hours of pre-disbursement financial management training and assigned experienced business mentors for 6 months.',
            ],
            [
                'place' => 'Study Zone Aleppo',
                'impact' => 'high',
                'name' => 'Grid power failure and internet outages during university exam peaks',
                'happened' => true,
                'solution' => 'Installed heavy-duty solar backup system, dual generator sets, and redundant fiber internet connections.',
            ],
            [
                'place' => 'Study Zone Aleppo',
                'impact' => 'medium',
                'name' => 'Center capacity saturation and overcrowding during midterm and final exam weeks',
                'happened' => true,
                'solution' => 'Implemented an automated online seat booking system with timed shift rotations to maximize access for all registered students.',
            ],
            [
                'place' => 'DISC Aleppo',
                'impact' => 'medium',
                'name' => 'Mismatches between technical training curriculum and rapidly evolving private sector demands',
                'happened' => false,
                'solution' => 'Conducted semi-annual labor market employer surveys and aligned syllabi with digital freelance and IT networking standards.',
            ],
            [
                'place' => 'School to School Aleppo',
                'impact' => 'high',
                'name' => 'Structural complications and hidden damage discovered during school wall rehabilitation',
                'happened' => true,
                'solution' => 'Engaged structural engineers for immediate on-site safety assessment and adapted BOQ contingency budgets.',
            ],
            [
                'place' => 'Houses & Facility Rehabilitation',
                'impact' => 'high',
                'name' => 'Delays in building materials delivery due to transport restrictions and supplier backlogs',
                'happened' => true,
                'solution' => 'Established framework agreements with multiple pre-vetted local construction suppliers and pre-stocked essential building materials.',
            ],
        ];
    }
}
