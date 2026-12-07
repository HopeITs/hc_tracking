<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Library program templates (Report Template Builder, Task 1.8): reusable
 * starting points of a program, several per program. They choose library
 * indicators (with who enters each) and bank questions; a report template
 * made from one remembers it in `program_template_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('program_templates')) {
            Schema::create('program_templates', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('program_id')->constrained('programs')->restrictOnDelete();
                $table->string('name', 150);
                $table->boolean('has_unapplied_changes')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('library_indicator_program_template')) {
            Schema::create('library_indicator_program_template', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('library_indicator_id')->constrained('library_indicators', indexName: 'lipt_library_indicator_id_foreign')->cascadeOnDelete();
                $table->foreignId('program_template_id')->constrained('program_templates', indexName: 'lipt_program_template_id_foreign')->cascadeOnDelete();
                $table->string('entered_by', 20);
                $table->timestamps();

                $table->unique(['library_indicator_id', 'program_template_id'], 'lipt_pair_unique');
            });
        }

        if (! Schema::hasTable('narrative_question_program_template')) {
            Schema::create('narrative_question_program_template', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('narrative_question_id')->constrained('narrative_questions', indexName: 'nqpt_narrative_question_id_foreign')->cascadeOnDelete();
                $table->foreignId('program_template_id')->constrained('program_templates', indexName: 'nqpt_program_template_id_foreign')->cascadeOnDelete();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['narrative_question_id', 'program_template_id'], 'nqpt_pair_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('narrative_question_program_template');
        Schema::dropIfExists('library_indicator_program_template');
        Schema::dropIfExists('program_templates');
    }
};
