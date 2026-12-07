<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExtraFieldType;
use App\Enums\NarrativeQuestionFrequency;
use Carbon\CarbonImmutable;
use Database\Factories\ProgramTemplateFieldFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An extra field of a program template; report templates made from it copy
 * it (`report_template_fields.source_field_id`). Written only by
 * SaveProgramTemplateField and RemoveProgramTemplateField.
 *
 * @property int $id
 * @property int $program_template_id
 * @property string $label_en
 * @property string $label_ar
 * @property ExtraFieldType $type
 * @property list<string>|null $options the choices of a Choice field
 * @property bool $is_required
 * @property NarrativeQuestionFrequency $frequency
 * @property int $sort_order
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['label_en', 'label_ar', 'type', 'options', 'is_required', 'frequency', 'sort_order'])]
class ProgramTemplateField extends Model
{
    /** @use HasFactory<ProgramTemplateFieldFactory> */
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
     * @return BelongsTo<ProgramTemplate, $this>
     */
    public function programTemplate(): BelongsTo
    {
        return $this->belongsTo(ProgramTemplate::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy($query->qualifyColumn('frequency'))
            ->orderBy($query->qualifyColumn('sort_order'))
            ->orderBy($query->qualifyColumn('id'));
    }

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
            'program_template_id' => 'integer',
            'type' => ExtraFieldType::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'frequency' => NarrativeQuestionFrequency::class,
            'sort_order' => 'integer',
        ];
    }
}
