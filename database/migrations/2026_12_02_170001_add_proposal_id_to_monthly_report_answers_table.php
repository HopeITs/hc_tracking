<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A quarter-end question is answered once per proposal whose quarter
     * ends that month; a monthly question keeps `proposal_id` NULL. The
     * table had no unique index before, so this adds the first: one answer
     * per report, question and proposal. A stored generated `slot_proposal_id`
     * (0 for a monthly answer) carries it, because MySQL lets NULLs repeat in
     * a unique index. The proposal FK cascades: the answer is about it.
     */
    public function up(): void
    {
        if (Schema::hasColumn('monthly_report_answers', 'proposal_id')) {
            throw new RuntimeException('monthly_report_answers.proposal_id already exists; this migration has partly run.');
        }

        Schema::table('monthly_report_answers', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->nullable()->after('report_template_question_id');

            $table->foreign('proposal_id', 'monthly_report_answers_proposal_foreign')
                ->references('id')->on('proposals')->cascadeOnDelete();
            $table->unsignedBigInteger('slot_proposal_id')->storedAs('COALESCE(proposal_id, 0)');
            $table->unique(['monthly_report_id', 'report_template_question_id', 'slot_proposal_id'], 'monthly_report_answers_slot_unique');
        });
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
};
