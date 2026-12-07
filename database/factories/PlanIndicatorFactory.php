<?php

namespace Database\Factories;

use App\Models\AnnualPlan;
use App\Models\Indicator;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanIndicator>
 */
class PlanIndicatorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A target is planned in an annual plan unless a caller says otherwise.
     * `period` is left to the column default.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_type' => 'annual_plan',
            'source_id' => AnnualPlan::factory(),
            'indicator_id' => Indicator::factory(),
            'target' => fake()->randomFloat(2, 100, 500000),
        ];
    }

    /**
     * A proposal target given a `proposal_location_id` takes that row's place
     * (D-91). Build the proposal's location rows before its targets.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (PlanIndicator $target): void {
            if ($target->source_type === 'proposal') {
                $this->linkToRow($target);
            }
        });
    }

    /**
     * Plan this target inside a donor proposal rather than an annual plan.
     */
    public function forProposal(?Proposal $proposal = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'source_type' => 'proposal',
            'source_id' => $proposal?->getKey() ?? Proposal::factory(),
        ]);
    }

    /**
     * Plan this target inside the given annual plan.
     */
    public function forAnnualPlan(AnnualPlan $annualPlan): static
    {
        return $this->state(fn (array $attributes): array => [
            'source_type' => 'annual_plan',
            'source_id' => $annualPlan->getKey(),
        ]);
    }

    /**
     * Link a proposal target to its row and copy the row's place.
     */
    private function linkToRow(PlanIndicator $target): void
    {
        $locationId = $target->getAttributes()['proposal_location_id'] ?? null;
        $row = $locationId === null ? null : ProposalLocation::query()->find((int) $locationId);

        if ($row === null) {
            return;
        }

        $target->fill(['proposal_location_id' => $row->id]);

        if ($target->city_id === null) {
            $target->fill(PlanIndicator::placeColumnsForRow($row));
        }
    }
}
