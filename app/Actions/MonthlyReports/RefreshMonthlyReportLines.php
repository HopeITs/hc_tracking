<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\MonthlyReportStatus;
use App\Models\MonthlyReport;
use App\Support\MonthlyReportGuard;
use App\Support\MonthlyReportLineBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Bring a draft up to date with its template (contracts §12.4, D-41): adds
 * the lines and shares confirmed since it was built and removes none, and
 * its existing lines follow the template again (MonthlyReportLineBuilder::
 * build()): who enters them, the fixed denominators (§13.1 item 1: `split`
 * = Σ shares, `shared` = the highest), fixed-ratio figures recomputed on
 * them, and in `shared` the line's figures on every share.
 */
final class RefreshMonthlyReportLines
{
    public function __construct(private MonthlyReportLineBuilder $builder) {}

    /**
     * @return array{lines: int, shares: int} rows created
     */
    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus): array
    {
        return DB::transaction(function () use ($report, $expectedStatus): array {
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'update');

            return $this->builder->build($locked);
        });
    }
}
