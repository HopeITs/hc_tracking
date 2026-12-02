<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bank questions a program template had chosen when its changes were last
 * carried to the running report templates. Applying to the running ones adds
 * what was chosen since and switches off what was dropped since, and leaves
 * every other question of a report template alone. Existing templates start
 * with their current choices, so their first apply carries nothing old.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('program_templates', 'applied_question_ids')) {
            Schema::table('program_templates', function (Blueprint $table): void {
                $table->json('applied_question_ids')->nullable()->after('has_unapplied_changes');
            });
        }

        foreach (DB::table('program_templates')->pluck('id') as $id) {
            DB::table('program_templates')->where('id', $id)->update([
                'applied_question_ids' => json_encode(DB::table('narrative_question_program_template')
                    ->where('program_template_id', $id)->orderBy('narrative_question_id')->pluck('narrative_question_id')->map(intval(...))->all()),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('program_templates', 'applied_question_ids')) {
            Schema::table('program_templates', function (Blueprint $table): void {
                $table->dropColumn('applied_question_ids');
            });
        }
    }
};
