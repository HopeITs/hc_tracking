<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A quarter-end question is answered once per proposal whose quarter
     * ends that month; a monthly question keeps `proposal_id` NULL. The
     * table had no unique index before, so this adds the first: one answer
     * per report, question and proposal. `slot_proposal_id` (0 for a monthly
     * answer) carries it, because NULLs repeat in a unique index. It is a
     * plain column the model fills (FillsProposalSlot): MySQL 8 refuses a
     * stored generated column over the cascading proposal FK (1215).
     *
     * Each step is skipped when already done, because MySQL DDL does not
     * roll back: a production run added `proposal_id` and its FK, then failed.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('monthly_report_answers', 'proposal_id')) {
            Schema::table('monthly_report_answers', function (Blueprint $table) {
                $table->unsignedBigInteger('proposal_id')->nullable()->after('report_template_question_id');
            });
        }

        if (! $this->hasForeignKey('monthly_report_answers_proposal_foreign')) {
            Schema::table('monthly_report_answers', function (Blueprint $table) {
                $table->foreign('proposal_id', 'monthly_report_answers_proposal_foreign')
                    ->references('id')->on('proposals')->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn('monthly_report_answers', 'slot_proposal_id')) {
            Schema::table('monthly_report_answers', function (Blueprint $table) {
                $table->unsignedBigInteger('slot_proposal_id')->default(0)->after('proposal_id');
            });
        }

        DB::table('monthly_report_answers')->whereNotNull('proposal_id')->update(['slot_proposal_id' => DB::raw('proposal_id')]);

        if (! Schema::hasIndex('monthly_report_answers', 'monthly_report_answers_slot_unique')) {
            Schema::table('monthly_report_answers', function (Blueprint $table) {
                $table->unique(['monthly_report_id', 'report_template_question_id', 'slot_proposal_id'], 'monthly_report_answers_slot_unique');
            });
        }
    }

    /**
     * The unique index starts with `monthly_report_id`, so MariaDB let it
     * stand in for that foreign key's own index and dropped the latter. The
     * plain index comes back first, or the unique cannot be dropped (1553).
     */
    public function down(): void
    {
        if (! Schema::hasIndex('monthly_report_answers', ['monthly_report_id'])) {
            Schema::table('monthly_report_answers', function (Blueprint $table) {
                $table->index('monthly_report_id', 'monthly_report_answers_report_foreign');
            });
        }

        Schema::table('monthly_report_answers', function (Blueprint $table) {
            $table->dropUnique('monthly_report_answers_slot_unique');
            $table->dropForeign('monthly_report_answers_proposal_foreign');
            $table->dropColumn(['slot_proposal_id', 'proposal_id']);
        });
    }

    private function hasForeignKey(string $name): bool
    {
        return collect(Schema::getForeignKeys('monthly_report_answers'))
            ->contains(fn (array $foreignKey): bool => $foreignKey['name'] === $name);
    }
};
