<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const Table = 'report_templates';

    private const Foreign = 'report_templates_project_id_foreign';

    private const Index = 'report_templates_project_id_index';

    /**
     * Y-18 slice 2 (D-92): `report_templates.project_id` goes. A template
     * names a place since Y-02 (D-75: city, program, centre or field work,
     * NOT NULL), and nothing reads or writes the column.
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): a
     * template that still points at a project and has no place would lose
     * it, so the migration stops and writes nothing. Then the foreign key is
     * dropped by name, the index by name, and the column.
     */
    public function up(): void
    {
        if (! Schema::hasColumn(self::Table, 'project_id')) {
            return;
        }

        $stranded = DB::table(self::Table)->whereNotNull('project_id')
            ->where(fn ($query) => $query->whereNull('city_id')->orWhereNull('program_id'))
            ->count();

        if ($stranded > 0) {
            throw new RuntimeException(self::Table." holds {$stranded} row(s) that point at a project and have no place; run projects:retire-audit. Nothing was changed.");
        }

        $foreign = collect(Schema::getForeignKeys(self::Table))->pluck('name');

        if ($foreign->contains(self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropForeign(self::Foreign));
        }

        if (Schema::hasIndex(self::Table, self::Index)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropIndex(self::Index));
        }

        if (Schema::hasIndex(self::Table, self::Foreign)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropIndex(self::Foreign));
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
            $table->unsignedBigInteger('project_id')->nullable()->after('id');
            $table->index('project_id', self::Table.'_project_id_index');
        });
    }
};
