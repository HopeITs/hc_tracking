<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Livewire\Concerns\MonthlyReports\EditsMonthlyReportActivities;
use App\Livewire\Concerns\MonthlyReports\EditsMonthlyReportBeneficiaries;
use App\Livewire\Concerns\MonthlyReports\EditsMonthlyReportFields;
use App\Livewire\Concerns\MonthlyReports\EditsMonthlyReportLines;
use App\Livewire\Concerns\MonthlyReports\EditsMonthlyReportRisks;
use App\Livewire\Concerns\MonthlyReports\ManagesMonthlyReportFiles;
use App\Livewire\Concerns\MonthlyReports\ReadsMonthlyReport;
use App\Livewire\Concerns\MonthlyReports\ReadsMonthlyReportContext;
use App\Livewire\Concerns\MonthlyReports\RunsMonthlyReportWorkflow;
use Livewire\Component;

/**
 * Stands in for monthly-reports/show.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the traits are never analysed.
 * Never instantiated.
 */
abstract class MonthlyReportShowPageHost extends Component
{
    use EditsMonthlyReportActivities;
    use EditsMonthlyReportBeneficiaries;
    use EditsMonthlyReportFields;
    use EditsMonthlyReportLines;
    use EditsMonthlyReportRisks;
    use ManagesMonthlyReportFiles;
    use ReadsMonthlyReport;
    use ReadsMonthlyReportContext;
    use RunsMonthlyReportWorkflow;
}
