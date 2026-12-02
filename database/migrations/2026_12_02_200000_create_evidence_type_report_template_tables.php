<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kinds of supporting file a monthly report must carry (Report Template
 * Builder, Task 2.4): one set per report template and one per program
 * template (copied to new report templates, and to running ones on apply).
 * Replaces the per-line `report_template_line_evidence_types`, which stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evidence_type_report_template')) {
            Schema::create('evidence_type_report_template', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('evidence_type_id')->constrained('evidence_types', indexName: 'et_rt_evidence_type_id_foreign')->restrictOnDelete();
                $table->foreignId('report_template_id')->constrained('report_templates', indexName: 'et_rt_report_template_id_foreign')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['evidence_type_id', 'report_template_id'], 'et_rt_pair_unique');
            });
        }

        if (! Schema::hasTable('evidence_type_program_template')) {
            Schema::create('evidence_type_program_template', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('evidence_type_id')->constrained('evidence_types', indexName: 'et_pt_evidence_type_id_foreign')->restrictOnDelete();
                $table->foreignId('program_template_id')->constrained('program_templates', indexName: 'et_pt_program_template_id_foreign')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['evidence_type_id', 'program_template_id'], 'et_pt_pair_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('evidence_type_program_template');
        Schema::dropIfExists('evidence_type_report_template');
    }
};
