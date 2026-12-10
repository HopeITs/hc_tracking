<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string Table = 'location_activity_statuses';

    /**
     * The indexes, old name => [new name, columns, unique].
     *
     * @var array<string, array{0: string, 1: list<string>, 2: bool}>
     */
    private const array Indexes = [
        'project_activity_statuses_location_result_unique' => ['location_activity_statuses_location_result_unique', ['proposal_location_id', 'result_id'], true],
        'project_activity_statuses_report_foreign' => ['location_activity_statuses_report_foreign', ['monthly_report_id'], false],
        'project_activity_statuses_result_foreign' => ['location_activity_statuses_result_foreign', ['result_id'], false],
    ];

    /**
     * The foreign keys, old name => [new name, column, referenced table, on delete].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    private const array ForeignKeys = [
        'project_activity_statuses_location_foreign' => ['location_activity_statuses_location_foreign', 'proposal_location_id', 'proposal_locations', 'cascade'],
        'project_activity_statuses_report_foreign' => ['location_activity_statuses_report_foreign', 'monthly_report_id', 'monthly_reports', 'restrict'],
        'project_activity_statuses_result_foreign' => ['location_activity_statuses_result_foreign', 'result_id', 'results', 'cascade'],
    ];

    /**
     * Project removal clean-up (2026-12-10): the table was renamed on
     * 2026-12-09 but its unique index and its three foreign keys (each with
     * its index) kept the old table's name. A foreign key cannot be renamed,
     * so each is dropped and added again under the new name; the indexes are
     * dropped and created again by name rather than with RENAME INDEX, which
     * older MariaDB lacks.
     *
     * Order matters on MariaDB and MySQL 8 alike: the foreign keys go first,
     * since the location key leans on the unique index (error 1553), and come
     * back last, when the renamed indexes are there for them to use. MySQL
     * DDL does not roll back, so every step checks before it acts and a run
     * stopped half-way can be run again. `down()` puts the old names back.
     */
    public function up(): void
    {
        $this->rename(forward: true);
    }

    public function down(): void
    {
        $this->rename(forward: false);
    }

    private function rename(bool $forward): void
    {
        if (! Schema::hasTable(self::Table)) {
            return;
        }

        foreach (self::ForeignKeys as $old => [$new]) {
            $this->dropForeignIfPresent($forward ? $old : $new);
        }

        foreach (self::Indexes as $old => [$new, $columns, $unique]) {
            [$from, $to] = $forward ? [$old, $new] : [$new, $old];

            if (! Schema::hasIndex(self::Table, $to)) {
                Schema::table(self::Table, fn (Blueprint $table) => $unique ? $table->unique($columns, $to) : $table->index($columns, $to));
            }

            if (Schema::hasIndex(self::Table, $from)) {
                Schema::table(self::Table, fn (Blueprint $table) => $unique ? $table->dropUnique($from) : $table->dropIndex($from));
            }
        }

        $present = $this->foreignKeyNames();

        foreach (self::ForeignKeys as $old => [$new, $column, $references, $onDelete]) {
            $name = $forward ? $new : $old;

            if (! in_array($name, $present, true)) {
                Schema::table(self::Table, fn (Blueprint $table) => $table->foreign($column, $name)->references('id')->on($references)->onDelete($onDelete));
            }
        }
    }

    private function dropForeignIfPresent(string $name): void
    {
        if (in_array($name, $this->foreignKeyNames(), true)) {
            Schema::table(self::Table, fn (Blueprint $table) => $table->dropForeign($name));
        }
    }

    /**
     * @return list<string>
     */
    private function foreignKeyNames(): array
    {
        return array_values(array_map(fn (array $key): string => (string) $key['name'], Schema::getForeignKeys(self::Table)));
    }
};
