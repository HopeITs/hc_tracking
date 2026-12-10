<?php

namespace Database\Factories;

use App\Enums\AssignmentStatus;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use Database\Factories\Concerns\CreatesHrRecords;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProposalLocation>
 */
class ProposalLocationFactory extends Factory
{
    use CreatesHrRecords;

    /**
     * A row with only its city: program, responsible and centers are what
     * the proposal fills in before approval. `is_new` and `sort` are left to
     * the column defaults.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'proposal_id' => Proposal::factory(),
            'city_id' => fn (): int => $this->createHrCity(),
        ];
    }

    /**
     * A place that is new to the organisation.
     */
    public function isNew(): static
    {
        return $this->state(['is_new' => true]);
    }

    /**
     * Field work, no center (D-88): the row runs across the city.
     */
    public function cityWide(): static
    {
        return $this->state(['city_wide' => true]);
    }

    /**
     * A complete row under a program with a responsible employee.
     */
    public function complete(): static
    {
        return $this->state([
            'program_id' => Program::factory(),
            'responsible_employee_id' => fn (): int => $this->createHrEmployee(),
        ]);
    }

    /**
     * A center whose responsible accepted it, on a proposal the donor approved
     * (spec 2026-12-09 §6.2): it waits only for MEAL's template. Carries the
     * five beneficiary targets. Unless the caller names a proposal, it gets a
     * running one for 2026, the period the old dated states used.
     */
    public function approved(): static
    {
        return $this->complete()->state([
            'proposal_id' => fn (): int => Proposal::factory()->running()->create([
                'planned_date_begin' => '2026-01-01',
                'planned_date_end' => '2026-12-31',
            ])->id,
            'target_beneficiaries' => 400,
            'target_men' => 100,
            'target_women' => 100,
            'target_boys' => 100,
            'target_girls' => 100,
        ])->afterCreating(function (ProposalLocation $row): void {
            // A row made while activity is not recorded (placeRow, seeders)
            // raised no acceptance request, so the acknowledged one is made here.
            $assignment = $row->currentAssignment('responsible_employee_id');

            if ($assignment !== null) {
                $assignment->forceFill(['status' => AssignmentStatus::Acknowledged->value, 'responded_at' => now()])->save();
            } elseif ($row->responsible_employee_id !== null) {
                $row->assignments()->create([
                    'field' => 'responsible_employee_id',
                    'employee_id' => (int) $row->responsible_employee_id,
                    'status' => AssignmentStatus::Acknowledged->value,
                    'responded_at' => now(),
                ]);
            }

            $row->unsetRelation('ownerAssignment');
        });
    }

    /**
     * The same as approved(), named for what the center waits on.
     */
    public function waitingForTemplate(): static
    {
        return $this->approved();
    }

    /**
     * A running center: approved, with MEAL's template confirmed.
     */
    public function active(): static
    {
        return $this->approved()->state(['template_confirmed_at' => '2026-01-01 00:00:00']);
    }

    /**
     * A center stopped on 1 Dec 2026, with a reason. A row with HR centers
     * stops through them, so chain this after withCenters().
     */
    public function stopped(): static
    {
        return $this->active()->state([
            'stopped_on' => '2026-12-01',
            'stopped_reason' => 'Stopped in a test.',
        ])->afterCreating(function (ProposalLocation $row): void {
            if (! $row->centers()->exists()) {
                return;
            }

            $row->centers()->update(['stopped_on' => '2026-12-01', 'stopped_reason' => 'Stopped in a test.']);
            // A query, not save(): saving a just-created row re-raises the
            // responsible's acceptance (HasAssignments syncs on wasRecentlyCreated).
            ProposalLocation::query()->whereKey($row->getKey())->update(['stopped_on' => null, 'stopped_reason' => null]);
            $row->setRawAttributes(['stopped_on' => null, 'stopped_reason' => null] + $row->getAttributes(), true);
            $row->unsetRelation('centers');
        });
    }

    /**
     * The old "closed" state: a stopped center.
     */
    public function closed(): static
    {
        return $this->stopped();
    }

    /**
     * The old "archived" state: a stopped center.
     */
    public function archived(): static
    {
        return $this->stopped();
    }

    /**
     * A row delivered at $count centers of its city (D-90: they reach one
     * shared target together). A row with centers is never city-wide (D-88).
     */
    public function withCenters(int $count = 1): static
    {
        return $this->state(['city_wide' => false])->afterCreating(function (ProposalLocation $row) use ($count): void {
            for ($made = 0; $made < $count; $made++) {
                $row->centers()->create(['center_id' => $this->createHrCenter((int) $row->city_id)]);
            }
        });
    }

    /**
     * A row whose responsible has refused the appointment: the row exists and
     * waits for the proposal to name someone else. `complete()` so there is a
     * responsible to refuse at all.
     */
    public function ownerRejected(): static
    {
        return $this->complete()->afterCreating(function (ProposalLocation $row): void {
            $row->currentAssignment('responsible_employee_id')?->forceFill([
                'status' => AssignmentStatus::Rejected->value,
                'responded_at' => now(),
            ])->save();
        });
    }

    /**
     * A row with a headline target but no disaggregation agreed: the two are
     * allowed to disagree, and this state makes that case reachable.
     */
    public function withoutDemographics(): static
    {
        return $this->state([
            'target_men' => null,
            'target_women' => null,
            'target_boys' => null,
            'target_girls' => null,
        ]);
    }
}
