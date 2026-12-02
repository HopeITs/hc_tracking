<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Y-18 slice 3 (D-92): `project_proposal` goes. A proposal funds its
     * location rows (D-93), and the beneficiaries the pivot held moved onto
     * the row in Y-17.
     *
     * Checked before any DDL (MySQL does not roll a DDL statement back): a
     * pair that no row of that proposal carries, or whose beneficiaries the
     * row does not hold, would be lost, so the migration stops and drops
     * nothing. Self-contained: no application class.
     */
    public function up(): void
    {
        if (! Schema::hasTable('project_proposal')) {
            return;
        }

        $rowOfPair = fn ($rows) => $rows->selectRaw('1')->from('proposal_locations as pl')
            ->whereColumn('pl.project_id', 'pp.project_id')
            ->whereColumn('pl.proposal_id', 'pp.proposal_id');

        $withoutRow = DB::table('project_proposal as pp')->whereNotExists($rowOfPair)->count();

        if ($withoutRow > 0) {
            throw new RuntimeException("project_proposal holds {$withoutRow} pair(s) that no location row of that proposal carries. Nothing was changed.");
        }

        $beneficiariesElsewhere = DB::table('project_proposal as pp')
            ->whereNotNull('pp.target_beneficiaries')
            ->whereNotExists(fn ($rows) => $rowOfPair($rows)->whereColumn('pl.target_beneficiaries', 'pp.target_beneficiaries'))
            ->count();

        if ($beneficiariesElsewhere > 0) {
            throw new RuntimeException("project_proposal holds {$beneficiariesElsewhere} beneficiary figure(s) that the location row does not. Nothing was changed.");
        }

        Schema::drop('project_proposal');
    }

    /**
     * The table comes back **empty**; the data is in the backup taken before
     * the Y-18 deploy.
     */
    public function down(): void
    {
        if (Schema::hasTable('project_proposal')) {
            return;
        }

        Schema::create('project_proposal', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('proposal_id');
            $table->timestamps();
            $table->unsignedInteger('target_beneficiaries')->nullable();

            $table->unique(['project_id', 'proposal_id'], 'project_proposal_project_id_proposal_id_unique');
            $table->foreign('proposal_id', 'project_proposal_proposal_id_foreign')->references('id')->on('proposals')->cascadeOnDelete();
        });
    }
};
