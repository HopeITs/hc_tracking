<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stored values that still named the retired project, as
     * [table, column, old value, new value].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private const array Values = [
        ['proposal_reviewers', 'slot', 'project_owner', 'center_responsible'],
        ['library_indicators', 'collected_by', 'project_team', 'center_team'],
        ['library_indicator_program_template', 'entered_by', 'project_team', 'center_team'],
        ['report_template_lines', 'entered_by', 'project_team', 'center_team'],
        ['monthly_report_lines', 'entered_by', 'project_team', 'center_team'],
        ['plan_updates', 'returned_to', 'project_manager', 'center_responsible'],
    ];

    /**
     * The activity whose properties list the changed rows under `projects`
     * (now `centers`).
     */
    private const string BeneficiariesChanged = 'proposal.beneficiaries_changed';

    /**
     * Project removal clean-up (2026-12-10): a center's responsible, its
     * team and the rows of a beneficiaries change stop being called a
     * project in what is stored:
     *  - `ReviewerSlot` `project_owner` → `center_responsible`;
     *  - `IndicatorCollector` `project_team` → `center_team`, in the library,
     *    the program templates, the report template lines and the monthly
     *    report lines, and as the `library_indicators.collected_by` default;
     *  - `plan_updates.returned_to` `project_manager` → `center_responsible`;
     *  - the `projects` key of `proposal.beneficiaries_changed` activities →
     *    `centers` (read and written in PHP: a JSON path update cannot
     *    rename an object key).
     *
     * Self-contained (no application class) and safe to re-run: each step
     * touches only what still carries the old name. `down()` puts the old
     * names back.
     */
    public function up(): void
    {
        $this->rewrite(forward: true);
    }

    public function down(): void
    {
        $this->rewrite(forward: false);
    }

    private function rewrite(bool $forward): void
    {
        foreach (self::Values as [$table, $column, $old, $new]) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where($column, $forward ? $old : $new)->update([$column => $forward ? $new : $old]);
            }
        }

        if (Schema::hasTable('library_indicators')) {
            Schema::table('library_indicators', function (Blueprint $table) use ($forward): void {
                $table->string('collected_by', 20)->default($forward ? 'center_team' : 'project_team')->change();
            });
        }

        $this->renameActivityKey($forward ? 'projects' : 'centers', $forward ? 'centers' : 'projects');
    }

    private function renameActivityKey(string $from, string $to): void
    {
        if (! Schema::hasTable('activities')) {
            return;
        }

        DB::table('activities')
            ->where('event', self::BeneficiariesChanged)
            ->where('properties', 'like', '%"'.$from.'"%')
            ->select(['id', 'properties'])
            ->lazyById(200, 'id')
            ->each(function (object $row) use ($from, $to): void {
                $properties = json_decode((string) $row->properties, true);

                if (! is_array($properties) || ! array_key_exists($from, $properties) || array_key_exists($to, $properties)) {
                    return;
                }

                $renamed = [];

                foreach ($properties as $key => $value) {
                    $renamed[$key === $from ? $to : $key] = $value;
                }

                DB::table('activities')->where('id', $row->id)->update([
                    'properties' => json_encode($renamed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
                ]);
            });
    }
};
