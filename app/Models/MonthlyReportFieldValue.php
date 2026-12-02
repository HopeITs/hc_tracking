<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\FillsProposalSlot;
use Carbon\CarbonImmutable;
use Database\Factories\MonthlyReportFieldValueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a monthly report holds for one extra field (once, or once per proposal
 * whose quarter ends that month). Written only by SaveMonthlyReportFieldValues;
 * `label` is the field as it read when answered.
 *
 * @property int $id
 * @property int $monthly_report_id
 * @property int|null $report_template_field_id
 * @property int|null $proposal_id
 * @property int $slot_proposal_id
 * @property string $label
 * @property string|null $value
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['monthly_report_id', 'report_template_field_id', 'proposal_id', 'label', 'value'])]
class MonthlyReportFieldValue extends Model
{
    /** @use HasFactory<MonthlyReportFieldValueFactory> */
    use FillsProposalSlot, HasFactory;

    /**
     * @return BelongsTo<MonthlyReport, $this>
     */
    public function monthlyReport(): BelongsTo
    {
        return $this->belongsTo(MonthlyReport::class);
    }

    /**
     * @return BelongsTo<ReportTemplateField, $this>
     */
    public function field(): BelongsTo
    {
        return $this->belongsTo(ReportTemplateField::class, 'report_template_field_id');
    }

    /**
     * @return BelongsTo<Proposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_report_id' => 'integer',
            'report_template_field_id' => 'integer',
            'proposal_id' => 'integer',
        ];
    }
}
