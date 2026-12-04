<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Two-step approval of a monthly report (Rami's answers, 2026-12-04). A sent
| report stays `submitted` while it moves from the MEAL officer to the MEAL
| Manager: `officer_approved_*` marks the officer's approval, `manager_returned_*`
| the MEAL Manager's last return to the officer. After the final approval the
| program manager marks it seen (`program_manager_seen_*`) and may leave notes
| (monthly_report_notes). MySQL DDL does not roll back, so each step is skipped
| when it already ran.
*/
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'officer_approved_at' => fn (Blueprint $table) => $table->timestamp('officer_approved_at')->nullable()->after('validated_by'),
            'officer_approved_by' => fn (Blueprint $table) => $table->foreignId('officer_approved_by')->nullable()->after('officer_approved_at')->constrained('users')->nullOnDelete(),
            'manager_returned_at' => fn (Blueprint $table) => $table->timestamp('manager_returned_at')->nullable()->after('officer_approved_by'),
            'manager_returned_by' => fn (Blueprint $table) => $table->foreignId('manager_returned_by')->nullable()->after('manager_returned_at')->constrained('users')->nullOnDelete(),
            'manager_return_reason' => fn (Blueprint $table) => $table->text('manager_return_reason')->nullable()->after('manager_returned_by'),
            'program_manager_seen_at' => fn (Blueprint $table) => $table->timestamp('program_manager_seen_at')->nullable()->after('manager_return_reason'),
            'program_manager_seen_by' => fn (Blueprint $table) => $table->foreignId('program_manager_seen_by')->nullable()->after('program_manager_seen_at')->constrained('users')->nullOnDelete(),
        ];

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('monthly_reports', $column)) {
                Schema::table('monthly_reports', fn (Blueprint $table) => $add($table));
            }
        }

        if (! Schema::hasTable('monthly_report_notes')) {
            Schema::create('monthly_report_notes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('monthly_report_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->text('body');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_report_notes');

        Schema::table('monthly_reports', function (Blueprint $table): void {
            foreach (['officer_approved_by', 'manager_returned_by', 'program_manager_seen_by'] as $foreign) {
                if (Schema::hasColumn('monthly_reports', $foreign)) {
                    $table->dropConstrainedForeignId($foreign);
                }
            }

            $table->dropColumn(array_values(array_filter(
                ['officer_approved_at', 'manager_returned_at', 'manager_return_reason', 'program_manager_seen_at'],
                fn (string $column): bool => Schema::hasColumn('monthly_reports', $column),
            )));
        });
    }
};
