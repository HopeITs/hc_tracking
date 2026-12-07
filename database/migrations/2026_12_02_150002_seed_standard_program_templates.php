<?php

declare(strict_types=1);

use App\Support\DefaultProgramTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One standard program template per active program, from its framework
 * indicators and the active bank questions. Skipped under tests (each test
 * migrates a fresh database and builds its own); DefaultProgramTemplates is
 * idempotent, so a re-run adds nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            DefaultProgramTemplates::ensure();
        }
    }

    /**
     * Removes the standard templates no report template uses.
     */
    public function down(): void
    {
        DB::table('program_templates')
            ->where('name', 'like', '% – standard')
            ->whereNotExists(fn ($used) => $used->select(DB::raw(1))
                ->from('report_templates')
                ->whereColumn('report_templates.program_template_id', 'program_templates.id'))
            ->delete();
    }
};
