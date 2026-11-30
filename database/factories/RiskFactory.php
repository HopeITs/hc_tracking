<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Risk;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Risk>
 */
class RiskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * `happened` is left to the column default so a new risk starts unrealised.
     *
     * A risk sits on a location row (Y-18): a complete row of its own proposal,
     * unless the caller puts it on a legacy project or a program, which carry
     * no row. The risk's proposal is the row's, filled in `configure()`. The
     * row is built without recording, so the only activity is the risk's own.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['Access restrictions', 'Currency devaluation', 'Supplier delay', 'Staff turnover']),
            'proposal_location_id' => fn (array $attributes): ?int => ($attributes['project_id'] ?? null) === null && ($attributes['program_id'] ?? null) === null && ($attributes['proposal_id'] ?? null) === null
                ? Activity::withoutRecording(fn (): int => ProposalLocation::factory()->complete()->create()->id)
                : null,
            'impact' => fake()->sentence(),
        ];
    }

    /**
     * A risk on a row carries the row's proposal (D-93), read once the row
     * is resolved rather than from a sibling closure (`.ai/rules/factories.md`).
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Risk $risk): void {
            if ($risk->proposal_location_id !== null && $risk->proposal_id === null) {
                $risk->proposal_id = ProposalLocation::query()->whereKey($risk->proposal_location_id)->value('proposal_id');
            }
        });
    }

    /**
     * Put the risk on a location row (Y-13, D-93): the row owns it, and the
     * risk carries the row's proposal and — until Y-18 — the row's project.
     */
    public function onRow(ProposalLocation $row): static
    {
        return $this->state(fn (array $attributes): array => [
            'proposal_location_id' => $row->id,
            'proposal_id' => $row->proposal_id,
            'project_id' => $row->project_id,
        ]);
    }

    /**
     * Put the risk on a program's results framework (no project, no proposal).
     */
    public function onProgram(Program $program): static
    {
        return $this->state(fn (array $attributes): array => [
            'program_id' => $program->id,
            'project_id' => null,
            'proposal_id' => null,
        ]);
    }

    /**
     * Put the risk on a proposal's logframe (no location row, no project).
     */
    public function onProposalFramework(Proposal $proposal): static
    {
        return $this->state(fn (array $attributes): array => [
            'proposal_id' => $proposal->id,
            'proposal_location_id' => null,
            'project_id' => null,
        ]);
    }

    /**
     * Indicate how likely the risk is and how hard it would hit, each 1–3.
     */
    public function rated(int $likelihood, int $severity): static
    {
        return $this->state(fn (array $attributes): array => [
            'likelihood' => $likelihood,
            'severity' => $severity,
        ]);
    }

    /**
     * Indicate that the risk materialised and was mitigated.
     */
    public function happened(): static
    {
        return $this->state(fn (array $attributes): array => [
            'happened' => true,
            'solution' => fake()->sentence(),
        ]);
    }
}
