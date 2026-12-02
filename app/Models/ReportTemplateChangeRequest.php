<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TemplateChangeRequestStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ReportTemplateChangeRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A center manager's request to the MEAL Manager to change a report template,
 * with the reason. `status`, `decided_*` and `reply` move only through
 * DecideReportTemplateChange.
 *
 * @property int $id
 * @property int $report_template_id
 * @property int $requested_by
 * @property string $body
 * @property string $reason
 * @property TemplateChangeRequestStatus $status
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $reply
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['report_template_id', 'requested_by', 'body', 'reason'])]
class ReportTemplateChangeRequest extends Model
{
    /** @use HasFactory<ReportTemplateChangeRequestFactory> */
    use HasFactory;

    /**
     * Mirror the column default so a request that has not been round-tripped
     * through the database still reports it under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'open',
    ];

    /**
     * @return BelongsTo<ReportTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ReportTemplate::class, 'report_template_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isOpen(): bool
    {
        return $this->status === TemplateChangeRequestStatus::Open;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'report_template_id' => 'integer',
            'requested_by' => 'integer',
            'decided_by' => 'integer',
            'status' => TemplateChangeRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
