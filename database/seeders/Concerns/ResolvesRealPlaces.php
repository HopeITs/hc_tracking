<?php

declare(strict_types=1);

namespace Database\Seeders\Concerns;

use App\Models\Proposal;
use App\Models\ProposalLocation;
use Database\Seeders\RealProjectsSeeder;
use Database\Seeders\RealProposalsSeeder;
use Illuminate\Support\Collection;

/**
 * The real data still names its places the way the organisation's list did,
 * "Micro Projects Aleppo", but the places are location rows of proposals now
 * (Y-18, D-93). One list entry fans out to one row per proposal that funds it
 * (`RealProposalsSeeder::projectProposals()`); a record that belongs to the
 * place as a whole goes to the row of the proposal whose period starts last
 * (D-94: the most recent proposal).
 */
trait ResolvesRealPlaces
{
    /**
     * Row ids of a named place, the most recent proposal's first.
     *
     * @return list<int>
     */
    protected function realRowIds(string $project): array
    {
        $payload = collect((new RealProjectsSeeder)->projects())->firstWhere('name', $project);

        if ($payload === null) {
            return [];
        }

        $proposalNames = collect((new RealProposalsSeeder)->projectProposals())
            ->where('project', $project)
            ->pluck('proposal');

        $proposals = Proposal::query()
            ->whereIn('name', $proposalNames)
            ->orderByDesc('planned_date_begin')
            ->orderByDesc('id')
            ->pluck('id');

        return array_values($proposals
            ->map(fn (int $proposalId): ?int => ProposalLocation::query()
                ->where('proposal_id', $proposalId)
                ->where('city_id', $payload['city_id'])
                ->where('program_id', $payload['program_id'])
                ->value('id'))
            ->reject(fn (mixed $id): bool => $id === null)
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * The row of the named place that belongs to the given proposal, or its
     * most recent row when no proposal is given.
     */
    protected function realRowId(string $project, ?int $proposalId = null): ?int
    {
        if ($proposalId === null) {
            return $this->realRowIds($project)[0] ?? null;
        }

        $payload = collect((new RealProjectsSeeder)->projects())->firstWhere('name', $project);

        return $payload === null ? null : ProposalLocation::query()
            ->where('proposal_id', $proposalId)
            ->where('city_id', $payload['city_id'])
            ->where('program_id', $payload['program_id'])
            ->value('id');
    }

    /**
     * @return Collection<string, int>
     */
    protected function realRowIdsByName(): Collection
    {
        return collect((new RealProjectsSeeder)->projects())
            ->pluck('name')
            ->mapWithKeys(fn (string $name): array => [$name => $this->realRowId($name)])
            ->reject(fn (?int $id): bool => $id === null)
            ->map(fn (?int $id): int => (int) $id);
    }
}
