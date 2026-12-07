<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fill each report template's supporting-file kinds with the union of the
 * evidence types its lines required, then each program template's with the
 * union of its report templates'. `report_template_line_evidence_types` is
 * left alone and no longer read.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $fromLines = DB::table('report_template_line_evidence_types as line_types')
            ->join('report_template_lines as lines', 'lines.id', '=', 'line_types.report_template_line_id')
            ->distinct()
            ->get(['lines.report_template_id', 'line_types.evidence_type_id']);

        foreach ($fromLines->chunk(500) as $chunk) {
            DB::table('evidence_type_report_template')->insertOrIgnore($chunk->map(fn (object $row): array => [
                'report_template_id' => $row->report_template_id,
                'evidence_type_id' => $row->evidence_type_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }

        $fromTemplates = DB::table('evidence_type_report_template as types')
            ->join('report_templates as templates', 'templates.id', '=', 'types.report_template_id')
            ->whereNotNull('templates.program_template_id')
            ->distinct()
            ->get(['templates.program_template_id', 'types.evidence_type_id']);

        foreach ($fromTemplates->chunk(500) as $chunk) {
            DB::table('evidence_type_program_template')->insertOrIgnore($chunk->map(fn (object $row): array => [
                'program_template_id' => $row->program_template_id,
                'evidence_type_id' => $row->evidence_type_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }
    }

    public function down(): void
    {
        DB::table('evidence_type_program_template')->delete();
        DB::table('evidence_type_report_template')->delete();
    }
};
