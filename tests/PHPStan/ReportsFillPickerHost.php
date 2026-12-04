<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use App\Livewire\Concerns\Reports\PicksMonthlyReportToFill;
use Livewire\Component;

/**
 * Stands in for reports/index so PHPStan analyses PicksMonthlyReportToFill.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read. Never instantiated.
 */
abstract class ReportsFillPickerHost extends Component
{
    use PicksMonthlyReportToFill;
}
