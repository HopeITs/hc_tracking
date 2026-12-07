<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReportTemplateWatcherFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person who reads one report template and its reports without filling or
 * reviewing them, and hears about its changes. With `can_comment` they may
 * also write in the template's comments. Written only by
 * SaveReportTemplatePeople.
 *
 * @property int $id
 * @property int $report_template_id
 * @property int $user_id
 * @property bool $can_comment
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['report_template_id', 'user_id', 'can_comment'])]
class ReportTemplateWatcher extends Model
{
    /** @use HasFactory<ReportTemplateWatcherFactory> */
    use HasFactory;

    /**
     * Mirror the column default so a row that has not been round-tripped
     * through the database still reports it under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'can_comment' => false,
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
            'can_comment' => 'boolean',
        ];
    }
}
