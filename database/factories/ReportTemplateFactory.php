<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReportTemplateStatus;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Project;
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
     * own (Y-18): an HR city and a program, "centre not set" (D-82), with no
     * legacy project. `configure()` gives it the proposal that carries it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // A legacy `project_id` passed to create() still sets the place, as
        // Y-02's backfill did (the project's center too).
        $fromProject = fn (array $attributes, string $column): mixed => Project::query()->whereKey($attributes['project_id'])->value($column);

        return [
            'project_id' => null,
            'city_id' => fn (array $attributes): int => ($attributes['project_id'] ?? null) === null ? $this->createHrCity() : (int) $fromProject($attributes, 'city_id'),
            'program_id' => fn (array $attributes): int => ($attributes['project_id'] ?? null) === null ? Program::factory()->create()->id : (int) $fromProject($attributes, 'program_id'),
            'center_id' => fn (array $attributes): ?int => ($attributes['project_id'] ?? null) === null ? null : $fromProject($attributes, 'center_id'),
        ];
    }

    /**
     * A template is carried, like the ones Y-02 backfilled, by a proposal
     * with a location row at its place whose responsible prepares its monthly
     * reports (D-84). A template made through `forPlace()` is attached to its
     * proposal before this runs (`hasAttached()`), so it is left alone; a test
     * that needs a template with no proposal detaches it.
     *
     * A template still given a legacy `project_id` takes that project's name,
     * period and manager, and its row carries the project (Y-11), until the
     * last such fixture is converted.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (ReportTemplate $template): void {
            if ($template->proposals()->exists()) {
                return;
            }

            Activity::withoutRecording(function () use ($template): void {
                $project = $template->project_id === null ? null : Project::query()->findOrFail($template->project_id);

                // Named after the project, so a legacy report reads as before now that pages name proposals (Y-03 slice 3).
                $proposal = Proposal::factory()->create(array_filter([
                    'name' => $project?->name,
                    'planned_date_begin' => $project?->start_date?->toDateString(),
                    'planned_date_end' => $project?->end_date?->toDateString(),
                ]));

                $rows = $project === null ? ProposalLocation::factory()->complete() : ProposalLocation::factory()->forProject($project);
                $row = $rows->create([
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
            'project_id' => null,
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
