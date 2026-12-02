<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExtraFieldType;
use App\Enums\NarrativeQuestionFrequency;
use Carbon\CarbonImmutable;
use Database\Factories\ReportTemplateFieldFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An extra field a report template asks beyond its lines and questions: the
 * MEAL Manager adds them per template or in a program template.
 * `source_field_id` is the program template field it was copied from.
 * Removing a field on a confirmed template sets `removed_from` (the first
 * month it is no longer asked) so submitted months keep it; on a pending
 * template the row goes. Written only by the SaveReportTemplateField,
 * MoveReportTemplateField and RemoveReportTemplateField actions and by the
 * program template copy.
 *
 * @property int $id
 * @property int $report_template_id
 * @property int|null $source_field_id
 * @property string $label_en
 * @property string $label_ar
 * @property ExtraFieldType $type
 * @property list<string>|null $options the choices of a Choice field
 * @property bool $is_required
 * @property NarrativeQuestionFrequency $frequency
 * @property int $sort_order
 * @property CarbonImmutable|null $removed_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['source_field_id', 'label_en', 'label_ar', 'type', 'options', 'is_required', 'frequency', 'sort_order'])]
class ReportTemplateField extends Model
{
    /** @use HasFactory<ReportTemplateFieldFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_required' => false,
        'frequency' => 'monthly',
        'sort_order' => 0,
    ];

    /**
     * A copy of a program template field for the template, last in its
     * frequency. Not saved.
     */
    public static function copiedFrom(ProgramTemplateField $source, ReportTemplate $template): self
    {
        $copy = new self([
            'source_field_id' => $source->id,
            'label_en' => $source->label_en,
            'label_ar' => $source->label_ar,
            'type' => $source->type,
            'options' => $source->options,
            'is_required' => $source->is_required,
            'frequency' => $source->frequency,
            'sort_order' => (int) $template->fields()->where('frequency', $source->frequency->value)->max('sort_order') + 1,
        ]);
        $copy->report_template_id = $template->id;

        return $copy;
    }

    /**
     * @return BelongsTo<ReportTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ReportTemplate::class, 'report_template_id');
    }

    /**
     * @return BelongsTo<ProgramTemplateField, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ProgramTemplateField::class, 'source_field_id');
    }

    /**
     * @return HasMany<MonthlyReportFieldValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(MonthlyReportFieldValue::class);
    }

    /**
     * Fields never removed: what a draft still asks.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('removed_from'));
    }

    /**
     * Grouped by frequency, each group in the order MEAL set.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy($query->qualifyColumn('frequency'))
            ->orderBy($query->qualifyColumn('sort_order'))
            ->orderBy($query->qualifyColumn('id'));
    }

    /**
     * The label in the current language; a field with no English label shows
     * its Arabic one.
     */
    public function localizedLabel(): string
    {
        if (app()->getLocale() === 'ar' || blank($this->label_en)) {
            return $this->label_ar;
        }

        return $this->label_en;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'report_template_id' => 'integer',
            'source_field_id' => 'integer',
            'type' => ExtraFieldType::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'frequency' => NarrativeQuestionFrequency::class,
            'sort_order' => 'integer',
            'removed_from' => 'immutable_date',
        ];
    }
}
