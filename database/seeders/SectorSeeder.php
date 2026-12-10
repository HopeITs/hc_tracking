<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\DefaultSectors;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The six D-47 sectors, and one sector for every seeded center that has
 * none, so the proposal's Centers section has something to show. Runs after
 * the seeders that write the centers. Query builder and insertOrIgnore only, so it is
 * idempotent and records no activity (DatabaseSeeder also wraps it in
 * Activity::withoutRecording).
 */
class SectorSeeder extends Seeder
{
    public function run(): void
    {
        DefaultSectors::ensure();

        $sectorIds = DB::table('sectors')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();

        if ($sectorIds === []) {
            return;
        }

        $now = now();

        $rows = DB::table('proposal_locations')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('proposal_location_sector')->whereColumn('proposal_location_sector.proposal_location_id', 'proposal_locations.id'))
            ->orderBy('id')
            ->pluck('id')
            ->values()
            ->map(fn (mixed $rowId, int $index): array => [
                'proposal_location_id' => (int) $rowId,
                'sector_id' => $sectorIds[$index % count($sectorIds)],
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->all();

        if ($rows !== []) {
            DB::table('proposal_location_sector')->insertOrIgnore($rows);
        }
    }
}
