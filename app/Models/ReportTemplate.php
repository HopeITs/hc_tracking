<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\RecordsActivity;
use App\Enums\ReportTemplateStatus;
use App\Notifications\TracksActivity;
use App\Support\MonthlyReportPreparers;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Database\Factories\ReportTemplateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A project's monthly report template (contracts.md §12.4, T33): which
 * library indicators the center manager reports each month, plus the
 * project's narrative questions. One per project, pre-filled as `pending` on
 * donor approval; MEAL's confirmation activates an approved project
 * (ConfirmReportTemplate → ActivateProject).
 *
 * Nothing is mass assigned: the pre-filler creates the row with `project_id`
 * set directly, and `status` / `confirmed_*` move only through
 * ConfirmReportTemplate.
 *
 * @property int $id
 * @property int|null $project_id Only for templates that existed before Y-02.
 * @property int $city_id
 * @property int $program_id
 * @property int|null $program_template_id
 * @property int|null $center_id
 * @property bool $city_wide
 * @property ReportTemplateStatus $status
 * @property bool $tracks_people_reached whether its monthly reports ask the "People reached this month" row
 * @property bool $splits_by_age whether the beneficiaries rows are split by age group
 * @property list<string>|null $age_groups the age groups; null means the default groups
 * @property CarbonImmutable|null $confirmed_at
 * @property int|null $confirmed_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ReportTemplate extends Model implements TracksActivity
{
    /** @use HasFactory<ReportTemplateFactory> */
    use HasFactory, RecordsActivity;

    /**
     * Mirror the column default so a template that has not been round-tripped
     * through the database still reports it under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'city_wide' => false,
        'tracks_people_reached' => true,
        'splits_by_age' => false,
    ];

    /**
     * The proposals this template reports for (Y-02, D-76).
     *
     * @return BelongsToMany<Proposal, $this>
     */
    public function proposals(): BelongsToMany
    {
        return $this->belongsToMany(Proposal::class, 'proposal_report_template')
            ->withPivot(['joined_at', 'joined_by']);
    }

    /**
     * The program of the template's place.
     *
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * The Library program template this one was made from, if any.
     *
     * @return BelongsTo<ProgramTemplate, $this>
     */
    public function programTemplate(): BelongsTo
    {
        return $this->belongsTo(ProgramTemplate::class);
    }

    /**
     * The place the template reports for (D-75).
     */
    public function place(): ReportPlace
    {
        return new ReportPlace($this->city_id, $this->program_id, $this->center_id, $this->city_wide);
    }

    /**
     * The location row of each of the given proposals at the template's city
     * and program (Y-15, D-93): the row whose calendar override and confirmed
     * activity statuses this template reads. A row is city × program, so a
     * proposal has at most one; a proposal with none is left out. One query.
     *
     * @param  list<int>  $proposalIds
     * @return array<int, int> proposal id => location row id
     */
    public function locationIdsByProposal(array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }

        $ids = [];

        foreach (ProposalLocation::query()
            ->whereIn('proposal_id', $proposalIds)
            ->where('city_id', $this->city_id)
            ->where('program_id', $this->program_id)
            ->orderByDesc('id')
            ->get(['id', 'proposal_id']) as $row) {
            $ids[(int) $row->proposal_id] = (int) $row->id;
        }

        return $ids;
    }

    /**
     * Templates at the place. An unset place matches none (D-82).
     *
     * @param  Builder<ReportTemplate>  $query
     */
    public function scopeAtPlace(Builder $query, ReportPlace $place): void
    {
        if ($place->isUnset()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('city_id', $place->cityId)
            ->where('program_id', $place->programId)
            ->where('city_wide', $place->cityWide)
            ->where('center_id', $place->centerId);
    }

    /**
     * The project of a template that existed before Y-02; null for newer
     * ones. Read only through PlaceBridge::legacyProjectIdFor().
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The monthly reports filed against this template, one per month (D-76).
     *
     * @return HasMany<MonthlyReport, $this>
     */
    public function monthlyReports(): HasMany
    {
        return $this->hasMany(MonthlyReport::class, 'report_template_id');
    }

    /**
     * The indicator lines, one per target.
     *
     * @return HasMany<ReportTemplateLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ReportTemplateLine::class);
    }

    /**
     * The kinds of supporting file each monthly report asks for; the pivot
     * says whether the kind is required (`is_required`) and carries a short
     * note for the center (`instruction`).
     *
     * @return BelongsToMany<EvidenceType, $this>
     */
    public function requiredFileTypes(): BelongsToMany
    {
        return $this->belongsToMany(EvidenceType::class, 'evidence_type_report_template')->withPivot(['is_required', 'instruction'])->withTimestamps();
    }

    /**
     * Each asked kind's setting from the pivot, by evidence type id: whether
     * it is required, and the note for the center. Read straight from
     * evidence_type_report_template, so it is typed and costs one query.
     *
     * @return array<int, array{is_required: bool, instruction: string|null}>
     */
    public function fileKindSettings(): array
    {
        return DB::table('evidence_type_report_template')
            ->where('report_template_id', $this->id)
            ->get(['evidence_type_id', 'is_required', 'instruction'])
            ->mapWithKeys(fn (object $row): array => [(int) $row->evidence_type_id => [
                'is_required' => (bool) $row->is_required,
                'instruction' => $row->instruction === null ? null : (string) $row->instruction,
            ]])
            ->all();
    }

    /**
     * The project's own copy of the narrative questions.
     *
     * @return HasMany<ReportTemplateQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(ReportTemplateQuestion::class);
    }

    /**
     * The extra fields the template asks, removed ones included (they keep
     * `removed_from`).
     *
     * @return HasMany<ReportTemplateField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(ReportTemplateField::class)->ordered();
    }

    /**
     * The people who fill the monthly report, the main one flagged (Task 1.6).
     *
     * @return HasMany<ReportTemplateFiller, $this>
     */
    public function fillers(): HasMany
    {
        return $this->hasMany(ReportTemplateFiller::class);
    }

    /**
     * The people who read the template and its reports without filling or
     * reviewing them; `can_comment` ones also comment.
     *
     * @return HasMany<ReportTemplateWatcher, $this>
     */
    public function watchers(): HasMany
    {
        return $this->hasMany(ReportTemplateWatcher::class);
    }

    /**
     * The main filler, or null while none is chosen or theirs is no longer
     * active (read fresh, never from the request memo).
     */
    public function mainFiller(): ?User
    {
        return app(MonthlyReportPreparers::class)->mainFiller($this, fresh: true);
    }

    /**
     * Requests from center managers to change this template.
     *
     * @return HasMany<ReportTemplateChangeRequest, $this>
     */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(ReportTemplateChangeRequest::class);
    }

    /**
     * Comments left on this template.
     *
     * @return HasMany<ReportTemplateComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ReportTemplateComment::class);
    }

    /**
     * The tracking user who confirmed the template.
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isConfirmed(): bool
    {
        return $this->status === ReportTemplateStatus::Confirmed;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'city_id' => 'integer',
            'program_id' => 'integer',
            'program_template_id' => 'integer',
            'center_id' => 'integer',
            'city_wide' => 'boolean',
            'tracks_people_reached' => 'boolean',
            'splits_by_age' => 'boolean',
            'age_groups' => 'array',
            'status' => ReportTemplateStatus::class,
            'confirmed_at' => 'datetime',
            'confirmed_by' => 'integer',
        ];
    }

    public function activityModule(): string
    {
        return 'report-templates';
    }

    /**
     * The project's name for a template that has one, else the program's.
     */
    public function activityLabel(): string
    {
        $projectId = $this->activityAttribute('project_id');

        if ($projectId !== null) {
            return (string) Project::query()->whereKey($projectId)->value('name');
        }

        return (string) Program::query()->whereKey($this->activityAttribute('program_id'))->first()?->name;
    }

    public function activityProgramId(): ?int
    {
        $programId = $this->activityAttribute('program_id');

        return $programId !== null ? (int) $programId : Project::programIdFor($this->activityAttribute('project_id'));
    }

    /**
     * Only the move to `confirmed` is a movement (report_template.confirmed);
     * lines added later are recorded by ConfirmReportTemplate as
     * report_template.lines_added through recordActivity().
     *
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return ['status' => 'confirmed'];
    }

    /**
     * The project, so MEAL oversight reaches the project's responsible officer.
     *
     * @return array{project_id?: int}
     */
    protected function activityProperties(string $event): array
    {
        $projectId = $this->activityAttribute('project_id');

        return $projectId === null ? [] : ['project_id' => (int) $projectId];
    }

    protected function activityEventForChange(string $field, mixed $old, mixed $new): ?string
    {
        if ($field !== 'status') {
            return null;
        }

        return ReportTemplateStatus::tryFrom((string) $new) === ReportTemplateStatus::Confirmed ? 'confirmed' : null;
    }
}
