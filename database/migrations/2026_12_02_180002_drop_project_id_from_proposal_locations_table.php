<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const Table = 'proposal_locations';

    private const Foreign = 'proposal_locations_project_id_foreign';

    /**
     * Y-18 slice 3 (D-92): `proposal_locations.project_id` goes. It was the
     * last link from a place to its project; what an old project id or slug
     * still needs is frozen in `project_redirects` (contracts §7).
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): the
     * redirects must have been written, and every project with a slug that a
     * row carries must be answered — by a redirect, or by a row that took its
     * slug. Otherwise
     * the migration stops and drops nothing. Self-contained.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        if (! Schema::hasTable('project_redirects')) {
            throw new RuntimeException('project_redirects does not exist; run its migration first. Nothing was changed.');
        }

        if (Schema::hasTable('projects')) {
            $unanswered = DB::table('proposal_locations as pl')
                ->join('projects as pr', 'pr.id', '=', 'pl.project_id')
                ->whereNotNull('pr.slug')
                ->whereNotExists(fn ($redirects) => $redirects->selectRaw('1')->from('project_redirects as r')->whereColumn('r.project_id', 'pl.project_id'))
                ->whereNotIn('pr.slug', DB::table('proposal_locations')->whereNotNull('slug')->select('slug'))
                ->distinct()
                ->count('pl.project_id');

            if ($unanswered > 0) {
                throw new RuntimeException("{$unanswered} project(s) carried by a location row have no redirect. Nothing was changed.");
            }
        }

        if (collect(Schema::getForeignKeys(self::Table))->pluck('name')->contains(self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropForeign(self::Foreign));
        }

        if (Schema::hasIndex(self::Table, self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropIndex(self::Foreign));
        }

        Schema::table(self::Table, fn (Blueprint $table) => $table->dropColumn('project_id'));
    }

    /**
     * The column comes back **empty**; the data is in the backup taken before
     * the Y-18 deploy. The foreign key is not restored: `projects` goes next.
     */
    public function down(): void
    {
        if (Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        Schema::table(self::Table, function (Blueprint $table): void {
            $table->unsignedBigInteger('project_id')->nullable()->after('proposal_id');
            $table->index('project_id', self::Table.'_project_id_index');
        });
    }
};
