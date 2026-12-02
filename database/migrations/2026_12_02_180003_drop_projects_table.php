<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Y-18 slice 3 (D-92): `projects` goes. Every reader moved to the
     * location rows (D-93) and every legacy `project_id` column has been
     * dropped; old links are answered by `project_redirects` (contracts §7).
     *
     * Checked before any DDL: no column may still point at the table, so the
     * migration stops while `proposal_locations.project_id` or either pivot
     * is there. Self-contained: no application class.
     */
    public function up(): void
    {
        if (! Schema::hasTable('projects')) {
            return;
        }

        $remaining = array_values(array_filter([
            Schema::hasColumn('proposal_locations', 'project_id') ? 'proposal_locations.project_id' : null,
            Schema::hasTable('project_proposal') ? 'project_proposal' : null,
            Schema::hasTable('project_sector') ? 'project_sector' : null,
        ]));

        if ($remaining !== []) {
            throw new RuntimeException('Still pointing at projects: '.implode(', ', $remaining).'. Nothing was changed.');
        }

        Schema::drop('projects');
    }

    /**
     * The table comes back **empty**, with the columns it last had; the data
     * is in the backup taken before the Y-18 deploy.
     */
    public function down(): void
    {
        if (Schema::hasTable('projects')) {
            return;
        }

        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->nullable()->unique('projects_slug_unique');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 50)->default('draft')->index('projects_status_index');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('schedule_weekend', 10)->default('sat-sun');
            $table->unsignedInteger('target_beneficiaries')->nullable();
            $table->unsignedInteger('target_men')->nullable();
            $table->unsignedInteger('target_women')->nullable();
            $table->unsignedInteger('target_boys')->nullable();
            $table->unsignedInteger('target_girls')->nullable();
            $table->unsignedBigInteger('city_id')->index('projects_city_id_index');
            $table->unsignedBigInteger('center_id')->nullable()->index('projects_center_id_index');
            $table->unsignedBigInteger('host_center_id')->nullable()->index('projects_host_center_id_index');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('user_id')->index('projects_user_id_foreign');
            $table->timestamps();
            $table->json('working_days')->nullable();

            $table->index(['start_date', 'end_date'], 'projects_start_date_end_date_index');
            $table->foreign('program_id', 'projects_program_id_foreign')->references('id')->on('programs')->cascadeOnDelete();
        });
    }
};
