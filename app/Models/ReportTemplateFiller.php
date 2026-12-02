<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReportTemplateFillerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person who fills one report template's monthly report. Exactly one per
 * template is the main filler (`is_main`), the rest are added beside them.
 * Written only by SaveReportTemplateFillers.
 *
 * @property int $id
 * @property int $report_template_id
 * @property int $user_id
 * @property bool $is_main
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['report_template_id', 'user_id', 'is_main'])]
class ReportTemplateFiller extends Model
{
    /** @use HasFactory<ReportTemplateFillerFactory> */
    use HasFactory;

    /**
     * Mirror the column default so a row that has not been round-tripped
     * through the database still reports it under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_main' => false,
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
            'user_id' => 'integer',
            'is_main' => 'boolean',
        ];
    }
}
