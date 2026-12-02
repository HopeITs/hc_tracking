<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monthly_report_beneficiaries')) {
            Schema::create('monthly_report_beneficiaries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('monthly_report_id')->constrained()->cascadeOnDelete();
                $table->string('kind', 20);
                $table->string('age_group', 20)->default('');
                $table->unsignedInteger('male')->default(0);
                $table->unsignedInteger('female')->default(0);
                $table->unsignedInteger('with_disability')->default(0);
                $table->timestamps();

                $table->unique(['monthly_report_id', 'kind', 'age_group'], 'monthly_report_beneficiaries_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_report_beneficiaries');
    }
};
