<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who answers a question: the center while the report is a draft, or the
     * governorate MEAL officer after it is sent. The bank sets it and every
     * template copy carries it.
     */
    public function up(): void
    {
        foreach (['narrative_questions', 'report_template_questions'] as $table) {
            if (Schema::hasColumn($table, 'answered_by')) {
                throw new RuntimeException("{$table}.answered_by already exists; this migration has partly run.");
            }
        }

        Schema::table('narrative_questions', function (Blueprint $table) {
            $table->string('answered_by', 20)->default('center')->after('frequency');
        });

        Schema::table('report_template_questions', function (Blueprint $table) {
            $table->string('answered_by', 20)->default('center')->after('frequency');
        });
    }

    public function down(): void
    {
        Schema::table('report_template_questions', function (Blueprint $table) {
            $table->dropColumn('answered_by');
        });

        Schema::table('narrative_questions', function (Blueprint $table) {
            $table->dropColumn('answered_by');
        });
    }
};
