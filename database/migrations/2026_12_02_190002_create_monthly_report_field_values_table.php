<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a report holds for an extra field. A monthly field has no proposal; a
 * quarter-end field has one value per proposal whose quarter ends that month.
 * `label` keeps the field as it read when answered. `slot_proposal_id` is
 * `proposal_id` or 0, filled by the model (FillsProposalSlot), so the unique
 * index can tell a monthly value from a per-proposal one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monthly_report_field_values')) {
            Schema::create('monthly_report_field_values', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('monthly_report_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('report_template_field_id')->nullable();
                $table->unsignedBigInteger('proposal_id')->nullable();
                $table->string('label', 150);
                $table->string('value', 2000)->nullable();
                $table->timestamps();

                $table->unsignedBigInteger('slot_proposal_id')->default(0);
                $table->foreign('report_template_field_id', 'monthly_report_field_values_field_foreign')->references('id')->on('report_template_fields')->nullOnDelete();
                $table->foreign('proposal_id', 'monthly_report_field_values_proposal_foreign')->references('id')->on('proposals')->cascadeOnDelete();
                $table->unique(['monthly_report_id', 'report_template_field_id', 'slot_proposal_id'], 'monthly_report_field_values_slot_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_report_field_values');
    }
};
