<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The extra fields a program template adds to every report template made
 * from it: a label in both languages, a type, when it is asked and whether
 * the report cannot be submitted without it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('program_template_fields')) {
            Schema::create('program_template_fields', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('program_template_id')->constrained()->cascadeOnDelete();
                $table->string('label_en', 150);
                $table->string('label_ar', 150);
                $table->string('type', 20);
                $table->json('options')->nullable();
                $table->boolean('is_required')->default(false);
                $table->string('frequency', 20)->default('monthly');
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('program_template_fields');
    }
};
