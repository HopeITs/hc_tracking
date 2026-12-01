<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Runs every showcase seeder in order, so each page and panel of the app has
 * fake data to show: the Desk, the Al-Wadi project, the Monthly Matrix, the
 * Report Tracker, annual plans with their monthly updates, the monthly report
 * extras (answers, files, risks, reopen requests), proposal change requests,
 * strategic plans, the risk library and to-dos. Then every program,
 * proposal, project, report and task is topped up record by record, and the
 * monthly seeders run once more so the places those top-ups added get their
 * monthly reports too.
 *
 * Demo data only. Not part of DatabaseSeeder. Run it by hand after the base
 * seed:
 *
 *     php artisan db:seed --class=ShowcaseEverythingSeeder
 *
 * Safe to run again: every seeder it calls is idempotent.
 */
class ShowcaseEverythingSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            DeskShowcaseSeeder::class,
            AlWadiShowcaseSeeder::class,
            MonthlyMatrixDemoSeeder::class,
            ReportTrackerDemoSeeder::class,
            AnnualPlanShowcaseSeeder::class,
            MonthlyReportShowcaseSeeder::class,
            ProposalStrategyShowcaseSeeder::class,
            RecordProgramShowcaseSeeder::class,
            RecordProposalShowcaseSeeder::class,
            RecordReportShowcaseSeeder::class,
            MonthlyMatrixDemoSeeder::class,
            MonthlyReportShowcaseSeeder::class,
        ]);
    }
}
