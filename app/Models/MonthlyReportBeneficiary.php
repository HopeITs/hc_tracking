<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BeneficiaryKind;
use Carbon\CarbonImmutable;
use Database\Factories\MonthlyReportBeneficiaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of a monthly report's beneficiaries table: the people of one kind
 * (and one age group when the program splits by age) counted as male and
 * female, with how many of them have a disability. The total is computed.
 *
 * @property int $id
 * @property int $monthly_report_id
 * @property BeneficiaryKind $kind
 * @property string $age_group empty when the rows are not split by age
 * @property int $male
 * @property int $female
 * @property int $with_disability
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['monthly_report_id', 'kind', 'age_group', 'male', 'female', 'with_disability'])]
class MonthlyReportBeneficiary extends Model
{
    /** @use HasFactory<MonthlyReportBeneficiaryFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<MonthlyReport, $this>
     */
    public function monthlyReport(): BelongsTo
    {
        return $this->belongsTo(MonthlyReport::class);
    }

    public function total(): int
    {
        return $this->male + $this->female;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_report_id' => 'integer',
            'kind' => BeneficiaryKind::class,
            'male' => 'integer',
            'female' => 'integer',
            'with_disability' => 'integer',
        ];
    }
}
