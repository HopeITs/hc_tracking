<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Y-18 slice 3 (D-92, D-93): `project_sector` goes. A place's sectors live
     * on its location row (`proposal_location_sector`, Y-16), so each sector a
     * project had is first copied onto every row that carries the project; a
     * pair already there is left as it is.
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): a
     * sector of a project that no row carries would be lost, so the migration
     * stops and drops nothing. Self-contained: no application class.
     */
    public function up(): void
    {
        if (! Schema::hasTable('project_sector')) {
            return;
        }

        $stranded = DB::table('project_sector as ps')
            ->whereNotExists(fn ($rows) => $rows->selectRaw('1')->from('proposal_locations as pl')->whereColumn('pl.project_id', 'ps.project_id'))
            ->count();

        if ($stranded > 0) {
            throw new RuntimeException("project_sector holds {$stranded} sector(s) of a project that no location row carries. Nothing was changed.");
        }

        $now = now();

        DB::table('project_sector as ps')
            ->join('proposal_locations as pl', 'pl.project_id', '=', 'ps.project_id')
            ->orderBy('pl.id')
            ->orderBy('ps.sector_id')
            ->get(['pl.id as row_id', 'ps.sector_id'])
            ->map(fn (object $pair): array => [
                'proposal_location_id' => (int) $pair->row_id,
                'sector_id' => (int) $pair->sector_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->chunk(500)
            ->each(fn ($chunk) => DB::table('proposal_location_sector')->insertOrIgnore($chunk->values()->all()));

        Schema::drop('project_sector');
    }

    /**
     * The table comes back **empty**: the pairs it held are on the location
     * rows now, and the projects they named are gone with slice 3. The data is
     * in the backup taken before the Y-18 deploy.
     */
    public function down(): void
    {
        if (Schema::hasTable('project_sector')) {
            return;
        }

        Schema::create('project_sector', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('sector_id');
            $table->timestamps();

            $table->unique(['project_id', 'sector_id'], 'project_sector_project_id_sector_id_unique');
            $table->foreign('sector_id', 'project_sector_sector_id_foreign')->references('id')->on('sectors')->restrictOnDelete();
        });
    }
};
