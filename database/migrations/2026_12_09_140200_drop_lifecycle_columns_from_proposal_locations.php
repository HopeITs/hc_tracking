<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Project removal (spec 2026-12-09 §6.1): a location row has no lifecycle
     * and no page of its own any more, so `status`, `start_date`, `end_date`,
     * `description` and `slug` go. The two migrations before this one have
     * translated the lifecycle into `joined_on` / `stopped_on` /
     * `template_confirmed_at` and kept every slug in `location_redirects`;
     * this refuses to run until both are in place.
     *
     * `down()` re-adds the columns. The slugs come back from
     * `location_redirects`; status and the dates are read back from the facts
     * (rebuildLifecycle()); the descriptions do not come back (they are in
     * the pre-deploy backup).
     */
    public function up(): void
    {
        if (! Schema::hasTable('location_redirects') || ! Schema::hasColumn('proposal_locations', 'stopped_on')) {
            throw new RuntimeException('Run 2026_12_09_140000 and 2026_12_09_140100 first: the lifecycle and the slugs must be kept before they are dropped.');
        }

        $indexes = array_column(Schema::getIndexes('proposal_locations'), 'name');

        Schema::table('proposal_locations', function (Blueprint $table) use ($indexes): void {
            if (in_array('proposal_locations_status_index', $indexes, true)) {
                $table->dropIndex('proposal_locations_status_index');
            }

            if (in_array('proposal_locations_slug_unique', $indexes, true)) {
                $table->dropUnique('proposal_locations_slug_unique');
            }
        });

        Schema::table('proposal_locations', function (Blueprint $table): void {
            foreach (['status', 'start_date', 'end_date', 'description', 'slug'] as $column) {
                if (Schema::hasColumn('proposal_locations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposal_locations', function (Blueprint $table): void {
            if (! Schema::hasColumn('proposal_locations', 'slug')) {
                $table->string('slug')->nullable()->after('sort');
            }

            if (! Schema::hasColumn('proposal_locations', 'status')) {
                $table->string('status', 20)->default('draft')->after('slug')->index('proposal_locations_status_index');
            }

            if (! Schema::hasColumn('proposal_locations', 'start_date')) {
                $table->date('start_date')->nullable()->after('status');
            }

            if (! Schema::hasColumn('proposal_locations', 'end_date')) {
                $table->date('end_date')->nullable()->after('start_date');
            }

            if (! Schema::hasColumn('proposal_locations', 'description')) {
                $table->text('description')->nullable();
            }
        });

        if (Schema::hasTable('location_redirects')) {
            $slugs = DB::table('location_redirects')->whereNull('legacy_project_id')->whereNotNull('slug')->get(['slug', 'proposal_location_id']);

            foreach ($slugs as $row) {
                DB::table('proposal_locations')->where('id', $row->proposal_location_id)->whereNull('slug')->update(['slug' => $row->slug]);
            }
        }

        $indexes = array_column(Schema::getIndexes('proposal_locations'), 'name');

        if (! in_array('proposal_locations_slug_unique', $indexes, true)) {
            Schema::table('proposal_locations', function (Blueprint $table): void {
                $table->unique('slug', 'proposal_locations_slug_unique');
            });
        }

        $this->rebuildLifecycle();
    }

    /**
     * Read each row's old `status`, `start_date` and `end_date` back from the
     * facts that replaced them, so a rollback does not leave every row a
     * draft:
     *
     *  - stopped (its own stop date, or every one of its HR centers stopped) → closed;
     *  - else MEAL confirmed its template → active;
     *  - else its responsible accepted it on a proposal the donor approved → approved;
     *  - else draft.
     *
     * start_date = the joined date (the row's, else the earliest of its HR
     * centers when each has one), else the proposal's actual or planned
     * start; end_date = the stop date (the row's, else the latest of its
     * stopped HR centers when all stopped), else the proposal's extended,
     * actual or planned end. Query builder only, so no later change of a
     * model can change what a rollback restores.
     */
    private function rebuildLifecycle(): void
    {
        if (! Schema::hasColumns('proposal_locations', ['joined_on', 'stopped_on', 'template_confirmed_at'])) {
            return;
        }

        $donorApproved = ['approved', 'active', 'final reports', 'completed'];
        $centerDates = Schema::hasColumns('proposal_location_centers', ['joined_on', 'stopped_on']);

        DB::table('proposal_locations as pl')
            ->leftJoin('proposals as p', 'p.id', '=', 'pl.proposal_id')
            ->select([
                'pl.id', 'pl.joined_on', 'pl.stopped_on', 'pl.template_confirmed_at', 'p.status as proposal_status',
                'p.actual_date_begin', 'p.planned_date_begin', 'p.extended_date_end', 'p.actual_date_end', 'p.planned_date_end',
            ])
            ->chunkById(500, function ($rows) use ($donorApproved, $centerDates): void {
                $ids = $rows->pluck('id')->all();
                $centers = $centerDates
                    ? DB::table('proposal_location_centers')->whereIn('proposal_location_id', $ids)->get(['proposal_location_id', 'joined_on', 'stopped_on'])->groupBy('proposal_location_id')
                    : collect();
                $answers = DB::table('assignments')
                    ->where('assignable_type', 'proposal_location')
                    ->whereIn('assignable_id', $ids)
                    ->where('field', 'responsible_employee_id')
                    ->where('status', '!=', 'superseded')
                    ->orderBy('id')
                    ->get(['assignable_id', 'status'])
                    ->keyBy('assignable_id');

                foreach ($rows as $row) {
                    $rowCenters = $centers->get($row->id, collect());
                    $joins = $rowCenters->pluck('joined_on');
                    $stops = $rowCenters->pluck('stopped_on');
                    $centerStart = $rowCenters->isNotEmpty() && ! $joins->contains(null) ? $joins->min() : null;
                    $centerStop = $rowCenters->isNotEmpty() && ! $stops->contains(null) ? $stops->max() : null;
                    $stoppedOn = $row->stopped_on ?? $centerStop;

                    $status = match (true) {
                        $stoppedOn !== null => 'closed',
                        $row->template_confirmed_at !== null => 'active',
                        $answers->get($row->id)?->status === 'acknowledged' && in_array($row->proposal_status, $donorApproved, true) => 'approved',
                        default => 'draft',
                    };

                    DB::table('proposal_locations')->where('id', $row->id)->update([
                        'status' => $status,
                        'start_date' => $row->joined_on ?? $centerStart ?? $row->actual_date_begin ?? $row->planned_date_begin,
                        'end_date' => $stoppedOn ?? $row->extended_date_end ?? $row->actual_date_end ?? $row->planned_date_end,
                    ]);
                }
            }, 'pl.id', 'id');
    }
};
