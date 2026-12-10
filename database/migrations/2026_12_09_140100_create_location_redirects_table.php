<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Project removal (spec 2026-12-09 §6.1): `location_redirects` keeps every
     * old link to a center page working once the page and the row's slug are
     * gone. Two kinds of row:
     *  - a row's own slug (`/projects/{slug}` of the last weeks), and
     *  - an old project's slug and id, carried over from `project_redirects`
     *    (Y-18), so `/projects/{old-slug}` and `?project={id}` keep landing.
     * Both point at a location row. Nothing else reads it.
     *
     * Self-contained and safe to re-run.
     */
    public function up(): void
    {
        if (! Schema::hasTable('location_redirects')) {
            Schema::create('location_redirects', function (Blueprint $table): void {
                $table->id();
                $table->string('slug')->nullable()->unique('location_redirects_slug_unique');
                $table->unsignedBigInteger('legacy_project_id')->nullable()->unique('location_redirects_legacy_project_id_unique');
                $table->foreignId('proposal_location_id')->constrained('proposal_locations', indexName: 'location_redirects_proposal_location_id_foreign')->cascadeOnDelete();
                $table->timestamps();
            });
        }

        $now = now();

        if (Schema::hasColumn('proposal_locations', 'slug')) {
            $rows = DB::table('proposal_locations')->whereNotNull('slug')->orderBy('id')->get(['id', 'slug']);

            foreach ($rows->chunk(500) as $chunk) {
                DB::table('location_redirects')->insertOrIgnore($chunk->map(fn (object $row): array => [
                    'slug' => $row->slug,
                    'legacy_project_id' => null,
                    'proposal_location_id' => (int) $row->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            }
        }

        if (Schema::hasTable('project_redirects')) {
            $old = DB::table('project_redirects')->orderBy('id')->get(['slug', 'project_id', 'proposal_location_id']);

            foreach ($old->chunk(500) as $chunk) {
                DB::table('location_redirects')->insertOrIgnore($chunk->map(fn (object $row): array => [
                    'slug' => $row->slug,
                    'legacy_project_id' => (int) $row->project_id,
                    'proposal_location_id' => (int) $row->proposal_location_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            }

            Schema::drop('project_redirects');
        }
    }

    /**
     * Brings `project_redirects` back with the old projects' rows; the rows'
     * own slugs return with the column in the drop migration's `down()`.
     */
    public function down(): void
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

        if (Schema::hasTable('location_redirects')) {
            $legacy = DB::table('location_redirects')->whereNotNull('legacy_project_id')->whereNotNull('slug')->get();

            foreach ($legacy as $row) {
                DB::table('project_redirects')->insertOrIgnore([
                    'slug' => $row->slug,
                    'project_id' => $row->legacy_project_id,
                    'proposal_location_id' => $row->proposal_location_id,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
            }
        }

        Schema::dropIfExists('location_redirects');
    }
};
