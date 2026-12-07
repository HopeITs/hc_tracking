<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report template's own copy of the extra fields. `source_field_id` points
 * back at the program template field it was copied from (no foreign key: when
 * the program template drops the field the id stays, so applying the change
 * still finds the copies to remove); `removed_from` records the month a
 * field was removed. A removed field is no longer asked by any draft, whatever
 * its month; submitted and validated reports keep the values they stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_template_fields')) {
            Schema::create('report_template_fields', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('report_template_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('source_field_id')->nullable();
                $table->string('label_en', 150);
                $table->string('label_ar', 150);
                $table->string('type', 20);
                $table->json('options')->nullable();
                $table->boolean('is_required')->default(false);
                $table->string('frequency', 20)->default('monthly');
                $table->unsignedInteger('sort_order')->default(0);
                $table->date('removed_from')->nullable();
                $table->timestamps();

                $table->index('source_field_id', 'report_template_fields_source_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_template_fields');
    }
};
