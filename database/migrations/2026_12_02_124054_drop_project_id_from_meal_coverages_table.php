<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const Table = 'meal_coverages';

    private const Foreign = 'meal_coverages_project_id_foreign';

    private const Index = 'meal_coverages_legacy_project_index';

    /**
     * Y-18 slice 2 (D-92): `meal_coverages.project_id` goes. Coverage names a
     * governorate or a reporting place since Y-14 (`scope_key`), and nothing
     * reads or writes the column; `projects:retire-data` deleted the last
     * project-scoped rows.
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): a
     * row that still points at a project and has no place key would lose what
     * it covers, so the migration stops and writes nothing. Then the foreign
     * key is dropped by name, the index by name, and the column.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        $stranded = DB::table(self::Table)->whereNotNull('project_id')->whereNull('scope_key')->count();

        if ($stranded > 0) {
            throw new RuntimeException(self::Table." holds {$stranded} row(s) that point at a project and at no place; run projects:retire-data. Nothing was changed.");
        }

        $foreign = collect(Schema::getForeignKeys(self::Table))->pluck('name');

        if ($foreign->contains(self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropForeign(self::Foreign));
        }

        foreach ([self::Index, self::Foreign] as $index) {
            if (Schema::hasIndex(self::Table, $index)) {
                Schema::table(self::Table, fn (Blueprint $table) => $table->dropIndex($index));
            }
        }

        Schema::table(self::Table, fn (Blueprint $table) => $table->dropColumn('project_id'));
    }

    /**
     * The column comes back **empty**: every value it held was dropped with
     * it. The data is in the backup taken before the Y-18 deploy (the
     * production checklist in wave4/handoffs/Y-18.md, step 1). The foreign
     * key is not restored: the table it pointed at goes in slice 3.
     */
    public function down(): void
    {
        if (Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        Schema::table(self::Table, function (Blueprint $table): void {
            $table->unsignedBigInteger('project_id')->nullable()->after('city_id');
            $table->index('project_id', self::Table.'_project_id_index');
        });
    }
};
