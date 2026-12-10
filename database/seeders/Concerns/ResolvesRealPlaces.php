<?php

declare(strict_types=1);

namespace Database\Seeders\Concerns;

use App\Models\Proposal;
use App\Models\ProposalLocation;
use Database\Seeders\RealPlacesSeeder;
use Database\Seeders\RealProposalsSeeder;
use Illuminate\Support\Collection;

/**
 * The real data still names its places the way the organisation's list did,
 * "Micro Projects Aleppo", but the places are location rows of proposals now
 * (Y-18, D-93). One list entry fans out to one row per proposal that funds it
 * (`RealProposalsSeeder::placeProposals()`); a record that belongs to the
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
    protected function realRowIds(string $place): array
    {
        $payload = collect((new RealPlacesSeeder)->places())->firstWhere('name', $place);

        if ($payload === null) {
            return [];
        }

        $proposalNames = collect((new RealProposalsSeeder)->placeProposals())
            ->where('place', $place)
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
    protected function realRowId(string $place, ?int $proposalId = null): ?int
    {
        if ($proposalId === null) {
            return $this->realRowIds($place)[0] ?? null;
        }

        $payload = collect((new RealPlacesSeeder)->places())->firstWhere('name', $place);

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
        return collect((new RealPlacesSeeder)->places())
            ->pluck('name')
            ->mapWithKeys(fn (string $name): array => [$name => $this->realRowId($name)])
            ->reject(fn (?int $id): bool => $id === null)
            ->map(fn (?int $id): int => (int) $id);
    }
}
