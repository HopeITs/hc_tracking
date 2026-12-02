<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a program (template) asks the "People reached this month" row,
     * whether its beneficiary rows are split by age group, and the age groups
     * (null = the default groups). A monthly report snapshots the layout at
     * its first beneficiaries save in `beneficiary_layout`.
     */
    public function up(): void
    {
        foreach (['report_templates', 'program_templates'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'tracks_people_reached')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->boolean('tracks_people_reached')->default(true);
                    $table->boolean('splits_by_age')->default(false);
                    $table->json('age_groups')->nullable();
                });
            }
        }

        if (! Schema::hasColumn('monthly_reports', 'beneficiary_layout')) {
            Schema::table('monthly_reports', function (Blueprint $table): void {
                $table->json('beneficiary_layout')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['report_templates', 'program_templates'] as $tableName) {
            if (Schema::hasColumn($tableName, 'tracks_people_reached')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn(['tracks_people_reached', 'splits_by_age', 'age_groups']);
                });
            }
        }

        if (Schema::hasColumn('monthly_reports', 'beneficiary_layout')) {
            Schema::table('monthly_reports', function (Blueprint $table): void {
                $table->dropColumn('beneficiary_layout');
            });
        }
    }
};
