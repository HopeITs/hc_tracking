<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const Table = 'plan_indicators';

    private const Foreign = 'plan_indicators_project_id_foreign';

    private const OldUnique = 'plan_indicators_source_indicator_project_unique';

    /**
     * Y-18 slice 2 (D-92): `plan_indicators.project_id` goes, after the
     * previous migration put `place_key` and its unique in place. A proposal
     * target is keyed on its row (`proposal_location_id`) and an annual-plan
     * target on its place columns (D-44); nothing reads or writes the column.
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): a
     * target that still points at a project and has neither a row nor a city
     * and program would lose its place, so the migration stops and writes
     * nothing. Then the project-keyed unique, the foreign key and its index
     * are dropped by name, and the column.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        $stranded = DB::table(self::Table)
            ->whereNotNull('project_id')
            ->whereNull('proposal_location_id')
            ->where(fn ($query) => $query->whereNull('city_id')->orWhereNull('program_id'))
            ->count();

        if ($stranded > 0) {
            throw new RuntimeException(self::Table." holds {$stranded} target(s) that point at a project and at no place; run projects:retire-audit. Nothing was changed.");
        }

        if (! Schema::hasIndex(self::Table, 'plan_indicators_source_indicator_place_unique')) {
            throw new RuntimeException('Run the place_key migration first: '.self::Table.' has no place-keyed unique. Nothing was changed.');
        }

        if (Schema::hasIndex(self::Table, self::OldUnique)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropUnique(self::OldUnique));
        }

        $foreign = collect(Schema::getForeignKeys(self::Table))->pluck('name');

        if ($foreign->contains(self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropForeign(self::Foreign));
        }

        if (Schema::hasIndex(self::Table, self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropIndex(self::Foreign));
        }

        Schema::table(self::Table, fn (Blueprint $table) => $table->dropColumn('project_id'));
    }

    /**
     * The column comes back **empty**, with its index but not the
     * project-keyed unique (every row would share NULL there, which a unique
     * allows, so it would assert nothing): the data is in the backup taken
     * before the Y-18 deploy (the production checklist in
     * wave4/handoffs/Y-18.md, step 1).
     */
    public function down(): void
    {
        if (Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        Schema::table(self::Table, function (Blueprint $table): void {
            $table->unsignedBigInteger('project_id')->nullable()->after('target_population');
            $table->index('project_id', self::Table.'_project_id_index');
        });
    }
};
