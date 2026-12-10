<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Project removal (spec 2026-12-09 §6.1): a center keeps two optional dates
     * of its own, joined on and stopped on, and the two facts that gated its
     * old lifecycle (the responsible accepted; MEAL confirmed its template).
     *
     * The dates sit on each HR center (`proposal_location_centers`), and on
     * the row itself only for a row that has no HR center (field work, or a
     * centre not set). An empty date means the proposal's own date.
     *
     * The data step translates the old `status`/`start_date`/`end_date` once,
     * before the drop migration that follows removes them:
     *  - joined_on   = start_date, only when later than the proposal's start;
     *  - stopped_on  = for closed/archived rows: the date of their last
     *                  close/archive activity, else the row's updated_at;
     *  - template_confirmed_at = updated_at for active/closed/archived rows;
     *  - a pending responsible acceptance on an approved/active/closed/
     *    archived row is marked acknowledged, so a row that ran yesterday
     *    still runs today.
     *  - a row with HR centers has its dates copied onto each center, and the
     *    row's own dates are left empty.
     *
     * Self-contained (no application class) and safe to re-run: MySQL DDL does
     * not roll back, so each step checks what is already done.
     */
    public function up(): void
    {
        Schema::table('proposal_locations', function (Blueprint $table): void {
            if (! Schema::hasColumn('proposal_locations', 'joined_on')) {
                $table->date('joined_on')->nullable()->after('sort');
            }

            if (! Schema::hasColumn('proposal_locations', 'stopped_on')) {
                $table->date('stopped_on')->nullable()->after('joined_on');
            }

            if (! Schema::hasColumn('proposal_locations', 'stopped_reason')) {
                $table->string('stopped_reason', 500)->nullable()->after('stopped_on');
            }

            if (! Schema::hasColumn('proposal_locations', 'template_confirmed_at')) {
                $table->timestamp('template_confirmed_at')->nullable()->after('stopped_reason');
            }
        });

        Schema::table('proposal_location_centers', function (Blueprint $table): void {
            if (! Schema::hasColumn('proposal_location_centers', 'joined_on')) {
                $table->date('joined_on')->nullable();
            }

            if (! Schema::hasColumn('proposal_location_centers', 'stopped_on')) {
                $table->date('stopped_on')->nullable();
            }

            if (! Schema::hasColumn('proposal_location_centers', 'stopped_reason')) {
                $table->string('stopped_reason', 500)->nullable();
            }
        });

        if (! Schema::hasColumn('proposal_locations', 'status')) {
            return;
        }

        $this->translateLifecycle();
    }

    public function down(): void
    {
        Schema::table('proposal_location_centers', function (Blueprint $table): void {
            foreach (['stopped_reason', 'stopped_on', 'joined_on'] as $column) {
                if (Schema::hasColumn('proposal_location_centers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('proposal_locations', function (Blueprint $table): void {
            foreach (['template_confirmed_at', 'stopped_reason', 'stopped_on', 'joined_on'] as $column) {
                if (Schema::hasColumn('proposal_locations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * Translate each row's old lifecycle into the new facts, in one
     * transaction. Prints what it did when run from the console.
     */
    private function translateLifecycle(): void
    {
        $counts = ['joined' => 0, 'stopped' => 0, 'template' => 0, 'accepted' => 0, 'centers' => 0];
        $stoppedRows = [];

        DB::transaction(function () use (&$counts, &$stoppedRows): void {
            $rows = DB::table('proposal_locations as pl')
                ->join('proposals as p', 'p.id', '=', 'pl.proposal_id')
                ->orderBy('pl.id')
                ->get([
                    'pl.id', 'pl.status', 'pl.start_date', 'pl.updated_at', 'pl.joined_on', 'pl.stopped_on', 'pl.template_confirmed_at',
                    DB::raw('coalesce(p.actual_date_begin, p.planned_date_begin) as proposal_start'),
                ]);

            foreach ($rows as $row) {
                $status = (string) $row->status;
                $updates = [];

                if ($row->joined_on === null && $row->start_date !== null && ($row->proposal_start === null || $row->start_date > $row->proposal_start)) {
                    $updates['joined_on'] = $row->start_date;
                    $counts['joined']++;
                }

                if ($row->stopped_on === null && in_array($status, ['closed', 'archived'], true)) {
                    $updates['stopped_on'] = $this->stopDateOf((int) $row->id, $row->updated_at);
                    $stoppedRows[] = $row->id.' → '.$updates['stopped_on'];
                    $counts['stopped']++;
                }

                if ($row->template_confirmed_at === null && in_array($status, ['active', 'closed', 'archived'], true)) {
                    $updates['template_confirmed_at'] = $row->updated_at ?? now();
                    $counts['template']++;
                }

                if (in_array($status, ['approved', 'active', 'closed', 'archived'], true)) {
                    $counts['accepted'] += DB::table('assignments')
                        ->where('assignable_type', 'proposal_location')
                        ->where('assignable_id', $row->id)
                        ->where('field', 'responsible_employee_id')
                        ->where('status', 'pending')
                        ->update(['status' => 'acknowledged', 'responded_at' => $row->updated_at ?? now(), 'updated_at' => now()]);
                }

                if ($updates !== []) {
                    DB::table('proposal_locations')->where('id', $row->id)->update($updates);
                }
            }

            $counts['centers'] = $this->moveDatesOntoCenters();
        });

        $this->report($counts, $stoppedRows);
    }

    /**
     * The day a closed or archived row stopped: its last close/archive
     * activity, else the day the row was last changed.
     */
    private function stopDateOf(int $rowId, ?string $updatedAt): string
    {
        $recorded = DB::table('activities')
            ->where('subject_type', 'proposal_location')
            ->where('subject_id', $rowId)
            ->whereIn('event', ['project.closed', 'project.archived'])
            ->max('created_at');

        return substr((string) ($recorded ?? $updatedAt ?? now()->toDateString()), 0, 10);
    }

    /**
     * Copy a row's dates onto each of its HR centers, then clear the row's
     * own: with HR centers, every date belongs to a center.
     */
    private function moveDatesOntoCenters(): int
    {
        $moved = 0;
        $rows = DB::table('proposal_locations')
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from('proposal_location_centers as c')->whereColumn('c.proposal_location_id', 'proposal_locations.id'))
            ->where(fn ($query) => $query->whereNotNull('joined_on')->orWhereNotNull('stopped_on'))
            ->get(['id', 'joined_on', 'stopped_on', 'stopped_reason']);

        foreach ($rows as $row) {
            $moved += DB::table('proposal_location_centers')
                ->where('proposal_location_id', $row->id)
                ->whereNull('joined_on')
                ->whereNull('stopped_on')
                ->update(['joined_on' => $row->joined_on, 'stopped_on' => $row->stopped_on, 'stopped_reason' => $row->stopped_reason]);

            DB::table('proposal_locations')->where('id', $row->id)->update(['joined_on' => null, 'stopped_on' => null, 'stopped_reason' => null]);
        }

        return $moved;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<string>  $stoppedRows
     */
    private function report(array $counts, array $stoppedRows): void
    {
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            return;
        }

        $lines = [
            sprintf('  Centers: %d joined late, %d stopped, %d with a confirmed template, %d acceptances recorded, %d HR centers given dates.', $counts['joined'], $counts['stopped'], $counts['template'], $counts['accepted'], $counts['centers']),
        ];

        if ($stoppedRows !== []) {
            $lines[] = '  Stopped (row id → stopped on): '.implode(', ', $stoppedRows);
        }

        fwrite(STDOUT, implode(PHP_EOL, $lines).PHP_EOL);
    }
};
