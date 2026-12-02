<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\RecordsActivity;
use App\Enums\ReportTemplateStatus;
use App\Notifications\TracksActivity;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Database\Factories\ReportTemplateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place's monthly report template (contracts.md §12.4, T33, D-75): which
 * library indicators the center manager reports each month, plus the
 * place's narrative questions. Pre-filled as `pending` on donor approval;
 * MEAL's confirmation activates the approved rows at its place
 * (ConfirmReportTemplate).
 *
 * Nothing is mass assigned: the pre-filler creates the row with its place
 * set directly, and `status` / `confirmed_*` move only through
 * ConfirmReportTemplate.
 *
 * @property int $id
 * @property int $city_id
 * @property int $program_id
 * @property int|null $center_id
 * @property bool $city_wide
 * @property ReportTemplateStatus $status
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
     * The project's own copy of the narrative questions.
     *
     * @return HasMany<ReportTemplateQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(ReportTemplateQuestion::class);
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
            'city_id' => 'integer',
            'program_id' => 'integer',
            'center_id' => 'integer',
            'city_wide' => 'boolean',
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
     * The program's name: a template names a place, not a project (D-75).
     */
    public function activityLabel(): string
    {
        return (string) Program::query()->whereKey($this->activityAttribute('program_id'))->first()?->name;
    }

    public function activityProgramId(): ?int
    {
        $programId = $this->activityAttribute('program_id');

        return $programId !== null ? (int) $programId : null;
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

    protected function activityEventForChange(string $field, mixed $old, mixed $new): ?string
    {
        if ($field !== 'status') {
            return null;
        }

        return ReportTemplateStatus::tryFrom((string) $new) === ReportTemplateStatus::Confirmed ? 'confirmed' : null;
    }
}
