<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_template_change_requests')) {
            Schema::create('report_template_change_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('report_template_id')->constrained()->cascadeOnDelete();
                $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
                $table->string('body', 1000);
                $table->string('reason', 1000);
                $table->string('status', 20)->default('open');
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('reply', 1000)->nullable();
                $table->timestamps();

                $table->index(['report_template_id', 'status'], 'report_template_change_requests_template_status_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_template_change_requests');
    }
};
