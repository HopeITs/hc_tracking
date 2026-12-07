<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| A kind of supporting file a report template asks for can now be optional,
| and carries a short note for the center (Rami's notes, 2026-12-04). Every
| kind already chosen stays required. MySQL DDL does not roll back, so each
| column is added only when missing.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('evidence_type_report_template', 'is_required')) {
            Schema::table('evidence_type_report_template', function (Blueprint $table): void {
                $table->boolean('is_required')->default(true)->after('report_template_id');
            });
        }

        if (! Schema::hasColumn('evidence_type_report_template', 'instruction')) {
            Schema::table('evidence_type_report_template', function (Blueprint $table): void {
                $table->string('instruction', 255)->nullable()->after('is_required');
            });
        }
    }

    public function down(): void
    {
        Schema::table('evidence_type_report_template', function (Blueprint $table): void {
            $table->dropColumn(['is_required', 'instruction']);
        });
    }
};
