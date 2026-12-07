<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Y-18 slice 3 (D-92, contracts §7): `project_redirects` keeps every old
     * `projects/{slug}` link working once `projects` is dropped. One row per
     * project a location row carries: the project's slug and id, and the row
     * of its most recent proposal (D-94, "else the row of the most recent
     * proposal"): the proposal whose period starts last (actual begin date,
     * else planned), then the highest row id. Nothing else reads the table.
     *
     * Self-contained: no application class, so `migrate:fresh` keeps working
     * after slice 3 deletes `ProjectSuccessor`. A project no row carries has
     * no successor and gets no redirect (D-80); `projects:retire-audit` has
     * counted those as zero before this runs.
     */
    public function up(): void
    {
        if (! Schema::hasTable('project_redirects')) {
            Schema::create('project_redirects', function (Blueprint $table): void {
                $table->id();
                $table->string('slug')->unique('project_redirects_slug_unique');
                $table->unsignedBigInteger('project_id')->unique('project_redirects_project_id_unique');
                $table->foreignId('proposal_location_id')->constrained('proposal_locations', indexName: 'project_redirects_proposal_location_id_foreign')->cascadeOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('projects') || ! Schema::hasColumn('proposal_locations', 'project_id')) {
            return;
        }

        $rows = DB::table('proposal_locations as pl')
            ->join('proposals as p', 'p.id', '=', 'pl.proposal_id')
            ->join('projects as pr', 'pr.id', '=', 'pl.project_id')
            ->whereNotNull('pl.project_id')
            ->whereNotNull('pr.slug')
            ->whereNotIn('pr.slug', DB::table('proposal_locations')->whereNotNull('slug')->select('slug'))
            ->orderBy('pl.project_id')
            ->orderByRaw('coalesce(p.actual_date_begin, p.planned_date_begin) desc')
            ->orderByDesc('pl.id')
            ->get(['pl.id as row_id', 'pl.project_id', 'pr.slug']);

        $now = now();
        $redirects = $rows->unique('project_id')->map(fn (object $row): array => [
            'slug' => $row->slug,
            'project_id' => (int) $row->project_id,
            'proposal_location_id' => (int) $row->row_id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all();

        foreach (array_chunk($redirects, 500) as $chunk) {
            DB::table('project_redirects')->insertOrIgnore($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_redirects');
    }
};
