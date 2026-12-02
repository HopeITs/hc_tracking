<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ProgramTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A reusable starting point of a program in the Library (Report Template
 * Builder, Task 1.8): the library indicators it reports (with who enters
 * each) and the bank questions it asks. A program has several; a report
 * template made from one keeps `program_template_id`.
 *
 * `has_unapplied_changes` moves only through UpdateProgramTemplateChoices
 * (set) and ApplyProgramTemplate (cleared), never by mass assignment.
 *
 * @property int $id
 * @property int $program_id
 * @property string $name
 * @property bool $has_unapplied_changes
 * @property bool $tracks_people_reached whether report templates made from it ask the "People reached this month" row
 * @property bool $splits_by_age whether the beneficiaries rows are split by age group
 * @property list<string>|null $age_groups the age groups; null means the default groups
 * @property list<int>|null $applied_question_ids Bank questions chosen when the changes last reached the running report templates.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['program_id', 'name'])]
class ProgramTemplate extends Model
{
    /** @use HasFactory<ProgramTemplateFactory> */
    use HasFactory;

    /**
     * Mirror the column default so a template that has not been round-tripped
     * through the database still reports it under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'has_unapplied_changes' => false,
        'tracks_people_reached' => true,
        'splits_by_age' => false,
    ];

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * The library indicators it reports; the pivot `entered_by` says who
     * enters each (an IndicatorCollector value).
     *
     * @return BelongsToMany<LibraryIndicator, $this>
     */
    public function indicators(): BelongsToMany
    {
        return $this->belongsToMany(LibraryIndicator::class, 'library_indicator_program_template')
            ->withPivot('entered_by')
            ->withTimestamps()
            ->orderBy('library_indicators.id');
    }

    /**
     * The bank questions it asks, in the order it sets.
     *
     * @return BelongsToMany<NarrativeQuestion, $this>
     */
    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(NarrativeQuestion::class, 'narrative_question_program_template')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('narrative_question_program_template.sort_order')
            ->orderBy('narrative_questions.id');
    }

    /**
     * The extra fields it adds to its report templates, in the order it sets.
     *
     * @return HasMany<ProgramTemplateField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(ProgramTemplateField::class)->ordered();
    }

    /**
     * The kinds of supporting file the monthly reports made from it must include.
     *
     * @return BelongsToMany<EvidenceType, $this>
     */
    public function requiredFileTypes(): BelongsToMany
    {
        return $this->belongsToMany(EvidenceType::class, 'evidence_type_program_template')->withTimestamps();
    }

    /**
     * The report templates made from this one.
     *
     * @return HasMany<ReportTemplate, $this>
     */
    public function reportTemplates(): HasMany
    {
        return $this->hasMany(ReportTemplate::class);
    }

    /**
     * Who enters each of its library indicators, read from the pivot.
     *
     * @return array<int, string> library indicator id => IndicatorCollector value, by id
     */
    public function enteredByIndicator(): array
    {
        $enteredBy = [];

        foreach (DB::table('library_indicator_program_template')->where('program_template_id', $this->id)->orderBy('library_indicator_id')->get(['library_indicator_id', 'entered_by']) as $row) {
            $enteredBy[(int) $row->library_indicator_id] = (string) $row->entered_by;
        }

        return $enteredBy;
    }

    /**
     * Where each of its bank questions is asked, read from the pivot.
     *
     * @return array<int, int> narrative question id => sort order
     */
    public function questionPositions(): array
    {
        $positions = [];

        foreach (DB::table('narrative_question_program_template')->where('program_template_id', $this->id)->orderBy('sort_order')->orderBy('narrative_question_id')->get(['narrative_question_id', 'sort_order']) as $row) {
            $positions[(int) $row->narrative_question_id] = (int) $row->sort_order;
        }

        return $positions;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'program_id' => 'integer',
            'has_unapplied_changes' => 'boolean',
            'tracks_people_reached' => 'boolean',
            'splits_by_age' => 'boolean',
            'age_groups' => 'array',
            'applied_question_ids' => 'array',
        ];
    }
}
