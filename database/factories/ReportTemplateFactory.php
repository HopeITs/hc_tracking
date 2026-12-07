<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReportTemplateStatus;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\Reporting\ReportPlace;
use Database\Factories\Concerns\CreatesHrRecords;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * `status` carries a database default (`pending`), so the definition leaves
 * it to the database (.ai/rules/seeders.md); use `confirmed()` for a
 * confirmed template.
 *
 * @extends Factory<ReportTemplate>
 */
class ReportTemplateFactory extends Factory
{
    use CreatesHrRecords;

    /**
     * Define the model's default state: a pending template at a place of its
     * own (Y-18): an HR city and a program, "centre not set" (D-82).
     * `configure()` gives it the proposal that carries it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'city_id' => fn (): int => $this->createHrCity(),
            'program_id' => fn (): int => Program::factory()->create()->id,
            'center_id' => null,
        ];
    }

    /**
     * A template is carried, like the ones Y-02 backfilled, by a proposal
     * with a location row at its place whose responsible prepares its monthly
     * reports (D-84). A template made through `forPlace()` is attached to its
     * proposal before this runs (`hasAttached()`), so it is left alone; a test
     * that needs a template with no proposal detaches it.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (ReportTemplate $template): void {
            if ($template->proposals()->exists()) {
                return;
            }

            Activity::withoutRecording(function () use ($template): void {
                $proposal = Proposal::factory()->create();
                $row = ProposalLocation::factory()->complete()->create([
                    'proposal_id' => $proposal->id,
                    'city_id' => $template->city_id,
                    'program_id' => $template->program_id,
                    'city_wide' => $template->city_wide,
                ]);

                if ($template->center_id !== null) {
                    $row->centers()->create(['center_id' => $template->center_id]);
                }

                $template->proposals()->attach($proposal->id, ['joined_at' => now()]);
            });
        });
    }

    /**
     * A template of the Y-02 kind: at the place, carried by the proposal,
     * with no legacy project.
     */
    public function forPlace(ReportPlace $place, Proposal $proposal): static
    {
        return $this->state([
            'city_id' => $place->cityId,
            'program_id' => $place->programId,
            'center_id' => $place->centerId,
            'city_wide' => $place->cityWide,
        ])->hasAttached($proposal, ['joined_at' => now()], 'proposals');
    }

    /**
     * A template MEAL has confirmed.
     */
    public function confirmed(): static
    {
        return $this->state(fn (): array => [
            'status' => ReportTemplateStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmed_by' => User::factory(),
        ]);
    }
}
