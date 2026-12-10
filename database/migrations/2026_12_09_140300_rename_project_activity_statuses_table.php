<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Project removal (spec 2026-12-09 §6.1): the activity statuses a monthly
     * report records per location row are named after the row, not after the
     * project that no longer exists. Index and foreign key names keep their
     * old text: renaming them buys nothing and costs a drop and re-add on a
     * table that holds report data.
     */
    public function up(): void
    {
        if (Schema::hasTable('project_activity_statuses') && ! Schema::hasTable('location_activity_statuses')) {
            Schema::rename('project_activity_statuses', 'location_activity_statuses');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('location_activity_statuses') && ! Schema::hasTable('project_activity_statuses')) {
            Schema::rename('location_activity_statuses', 'project_activity_statuses');
        }
    }
};
