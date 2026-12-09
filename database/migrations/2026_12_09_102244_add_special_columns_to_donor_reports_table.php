<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Special donor reports (2026-12-09): one report built in the builder for
     * several same-donor proposals of one program.
     *
     * - `series` keeps a special report's versions apart from the regular
     *   report of the same agreement, type and months ('' = regular; a UUID
     *   per special report, kept by Regenerate). It joins the unique key.
     * - `program_id` is the program the special report was built for.
     * - `donor_proposal_donor_report` lists every agreement it covers, the
     *   lead (`donor_reports.donor_proposal_id`) included, in tick order.
     */
    public function up(): void
    {
        // MySQL DDL does not roll back: refuse to run over a half-applied copy.
        foreach (['series', 'program_id'] as $column) {
            if (Schema::hasColumn('donor_reports', $column)) {
                throw new RuntimeException("donor_reports.{$column} already exists; this migration has partly run.");
            }
        }

        if (Schema::hasTable('donor_proposal_donor_report')) {
            throw new RuntimeException('donor_proposal_donor_report already exists; this migration has partly run.');
        }

        Schema::table('donor_reports', function (Blueprint $table) {
            $table->string('series', 36)->default('')->after('version');
            $table->foreignId('program_id')->nullable()->after('donor_proposal_id')->constrained('programs')->nullOnDelete();
        });

        Schema::table('donor_reports', function (Blueprint $table) {
            $table->dropUnique('donor_reports_agreement_period_version_unique');
            $table->unique(['donor_proposal_id', 'type', 'period_start', 'period_end', 'series', 'version'], 'donor_reports_agreement_period_series_version_unique');
        });

        Schema::create('donor_proposal_donor_report', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donor_report_id')->constrained('donor_reports')->cascadeOnDelete();
            $table->foreignId('donor_proposal_id')->constrained('donor_proposal')->restrictOnDelete();
            $table->unsignedTinyInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['donor_proposal_id', 'donor_report_id'], 'donor_report_agreement_unique');
        });
    }

    /**
     * Rolling back would put special and regular reports of the same
     * agreement and months under one unique key again; refuse while any
     * special report exists instead of failing halfway.
     */
    public function down(): void
    {
        if (DB::table('donor_reports')->where('series', '!=', '')->exists()) {
            throw new RuntimeException('Special donor reports exist; delete them before rolling this migration back.');
        }

        Schema::dropIfExists('donor_proposal_donor_report');

        Schema::table('donor_reports', function (Blueprint $table) {
            $table->dropUnique('donor_reports_agreement_period_series_version_unique');
            $table->unique(['donor_proposal_id', 'type', 'period_start', 'period_end', 'version'], 'donor_reports_agreement_period_version_unique');
        });

        Schema::table('donor_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('program_id');
            $table->dropColumn('series');
        });
    }
};
