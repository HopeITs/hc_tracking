<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const Table = 'plan_indicators';

    private const Unique = 'plan_indicators_source_indicator_place_unique';

    /**
     * The place a target is unique at (contracts.md §12.1): its location row
     * for a proposal target, else `city-program-center-city_wide` (D-44: one
     * annual-plan target per indicator per center), else `0`.
     */
    private const Expression = "case when proposal_location_id is not null then cast(proposal_location_id as char) when city_id is not null then concat(city_id, '-', coalesce(program_id, ''), '-', coalesce(center_id, ''), '-', city_wide) else '0' end";

    /**
     * Y-18 slice 2 (D-92): `place_key`, a stored generated column, and the
     * unique (`source_type`, `source_id`, `indicator_id`, `place_key`) that
     * replaces the project-keyed one. Additive: the old unique and
     * `project_id` go in the next migration.
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): two
     * targets of one source and indicator at the same place would break the
     * new unique, so they are listed and the migration stops, writing
     * nothing. They are resolved by hand, never guessed (D-80).
     */
    public function up(): void
    {
        if (Schema::hasColumn(self::Table, 'place_key')) {
            return;
        }

        $duplicates = DB::table(self::Table)
            ->selectRaw('source_type, source_id, indicator_id, ('.self::Expression.') as place, group_concat(id order by id) as ids')
            ->groupByRaw('source_type, source_id, indicator_id, ('.self::Expression.')')
            ->havingRaw('count(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Targets that would share a place under '.self::Unique.', plan_indicators ids: '.$duplicates->pluck('ids')->implode('; ').'. Resolve them, then run this again. Nothing was changed.');
        }

        Schema::table(self::Table, function (Blueprint $table): void {
            $table->string('place_key', 100)->storedAs(self::Expression)->after('all_centers');
        });

        Schema::table(self::Table, function (Blueprint $table): void {
            $table->unique(['source_type', 'source_id', 'indicator_id', 'place_key'], self::Unique);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn(self::Table, 'place_key')) {
            return;
        }

        if (Schema::hasIndex(self::Table, self::Unique)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropUnique(self::Unique));
        }

        Schema::table(self::Table, fn (Blueprint $table) => $table->dropColumn('place_key'));
    }
};
