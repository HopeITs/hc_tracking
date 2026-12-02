<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('report_templates', 'program_template_id')) {
            Schema::table('report_templates', function (Blueprint $table): void {
                $table->foreignId('program_template_id')->nullable()->after('program_id')->constrained('program_templates')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('report_templates', 'program_template_id')) {
            Schema::table('report_templates', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('program_template_id');
            });
        }
    }
};
