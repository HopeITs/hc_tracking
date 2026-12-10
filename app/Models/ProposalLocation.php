<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasAssignments;
use App\Concerns\RecordsParentActivity;
use App\Enums\AssignmentStatus;
use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Notifications\ActivityRecorder;
use App\Notifications\TracksActivity;
use App\Observers\MediaOwnerObserver;
use App\Observers\ProposalLocationObserver;
use App\Support\Locations\MonthlyReportsAtRows;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Database\Factories\ProposalLocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

/**
 * One location row of a proposal (contracts.md §7, W-34a, D-62): a city, and
 * optionally the program, the responsible employee and the centers the work
 * runs from. `is_new` says the place is new to the organisation; `city_wide` (D-88) says the
 * program runs across the city with no center, so the row holds none. The
 * row is the place itself (D-93; Y-18 dropped the project it once carried).
 * City, employee and center ids are HR ids, never copied names.
 *
 * Rows are written only by SaveProposal (as a set), the link wrappers and
 * the backfill. Their changes are recorded once on the proposal as
 * `proposal.locations_changed` with counts, so this model records no event
 * of its own.
 *
 * @property int $id
 * @property int $proposal_id
 * @property int $city_id
 * @property int|null $program_id
 * @property int|null $responsible_employee_id
 * @property bool $is_new
 * @property bool $city_wide
 * @property int $sort
 * @property CarbonImmutable|null $joined_on
 * @property CarbonImmutable|null $stopped_on
 * @property string|null $stopped_reason
 * @property CarbonImmutable|null $template_confirmed_at
 * @property string $schedule_weekend
 * @property list<int>|null $working_days
 * @property int|null $target_beneficiaries
 * @property int|null $target_men
 * @property int|null $target_women
 * @property int|null $target_boys
 * @property int|null $target_girls
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'proposal_id',
    'city_id',
    'program_id',
    'responsible_employee_id',
    'is_new',
    'city_wide',
    'sort',
    'joined_on',
    'stopped_on',
    'stopped_reason',
    'schedule_weekend',
    'working_days',
    'target_beneficiaries',
    'target_men',
    'target_women',
    'target_boys',
    'target_girls',
])]
#[ObservedBy([MediaOwnerObserver::class, ProposalLocationObserver::class])]
class ProposalLocation extends Model implements TracksActivity
{
    /** @use HasFactory<ProposalLocationFactory> */
    use HasAssignments, HasFactory, RecordsParentActivity;

    /**
     * Mirror the column defaults so an unrefreshed model reads them.
     * `Model::shouldBeStrict` is on outside production, so a factory that
     * omits a defaulted column would otherwise raise MissingAttributeException.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_new' => false,
        'city_wide' => false,
        'sort' => 0,
        'schedule_weekend' => 'sat-sun',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'city_id' => 'integer',
            'program_id' => 'integer',
            'responsible_employee_id' => 'integer',
            'is_new' => 'boolean',
            'city_wide' => 'boolean',
            'sort' => 'integer',
            'joined_on' => 'date',
            'stopped_on' => 'date',
            'template_confirmed_at' => 'datetime',
            'working_days' => 'array',
            'target_beneficiaries' => 'integer',
            'target_men' => 'integer',
            'target_women' => 'integer',
            'target_boys' => 'integer',
            'target_girls' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Proposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * The HR employee responsible for this row.
     *
     * A plain lookup against the read-only HR connection, like every other
     * HR link: no join crosses the two databases.
     *
     * @return BelongsTo<HrEmployee, $this>
     */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'responsible_employee_id');
    }

    /**
     * The HR centers of this row, each with its own joined / stopped dates.
     *
     * @return HasMany<ProposalLocationCenter, $this>
     */
    public function centers(): HasMany
    {
        return $this->hasMany(ProposalLocationCenter::class)->orderBy('center_id');
    }

    /**
     * "City · program" for each row, the name a target's location carries
     * (Y-10). Cities are read from HR in one query; a row still waiting for
     * its program shows the city alone. Load `program` on the rows first.
     *
     * @param  iterable<ProposalLocation>  $rows
     * @return array<int, string> row id => label
     */
    public static function placeLabels(iterable $rows): array
    {
        $rows = collect($rows);
        $cities = HrCity::query()
            ->whereKey($rows->pluck('city_id')->unique()->values()->all())
            ->get(['id', 'name_en', 'name_ar'])
            ->keyBy('id');

        return $rows->mapWithKeys(function (ProposalLocation $row) use ($cities): array {
            $city = $cities->get($row->city_id)->name ?? __('common.unknown_city');
            $program = $row->program_id === null ? null : $row->program?->name;

            return [$row->id => $program === null ? $city : $city.' · '.$program];
        })->all();
    }

    /**
     * Whether this row's first centre is one HR has deactivated (D-66). Read from the in-memory HR
     * lookup, so a page of rows costs no query per row. A city-wide row is
     * field work (D-88) and has no centre to be inactive.
     */
    public function hasInactiveCenter(): bool
    {
        $centerId = $this->centerIds()[0] ?? null;

        if ($centerId === null) {
            return false;
        }

        try {
            return HrCenter::remembered($centerId)?->is_active === false;
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * The indicator instances scoped to this row (Y-16, D-93). An instance
     * with no row is shared by the proposal's rows, so this relation is the
     * row's own set.
     *
     * @return HasMany<Indicator, $this>
     */
    public function indicators(): HasMany
    {
        return $this->hasMany(Indicator::class, 'proposal_location_id');
    }

    /**
     * The reports of this row's place once read; see monthlyReports().
     *
     * @var Collection<int, MonthlyReport>|null
     */
    protected ?Collection $monthlyReportsAtPlace = null;

    /**
     * The monthly reports of this row's place, oldest first (Y-16).
     *
     * Not a relation: a monthly report belongs to a **template**, and a
     * template reaches a row only by matching its place, which no foreign key
     * expresses (App\Support\Locations\MonthlyReportsAtRows); two proposals
     * may share a place (D-77).
     *
     * A list of rows should fill this in one read with setMonthlyReports();
     * a single row may read it here.
     *
     * @return Collection<int, MonthlyReport>
     */
    public function monthlyReports(): Collection
    {
        return $this->monthlyReportsAtPlace ??= app(MonthlyReportsAtRows::class)->forRow($this);
    }

    /**
     * Hand the row the reports a list already read for it (one query for the
     * page instead of two per row).
     *
     * @param  Collection<int, MonthlyReport>  $reports
     */
    public function setMonthlyReports(Collection $reports): void
    {
        $this->monthlyReportsAtPlace = $reports;
    }

    /**
     * The register risks raised against this row (Y-13, D-93). Logframe risks
     * belong to a proposal and are not here.
     *
     * @return HasMany<Risk, $this>
     */
    public function risks(): HasMany
    {
        return $this->hasMany(Risk::class, 'proposal_location_id');
    }

    /**
     * The proposal targets of this row (Y-10, D-91): one per indicator.
     *
     * @return HasMany<PlanIndicator, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(PlanIndicator::class, 'proposal_location_id');
    }

    /**
     * The HR city of the row, from the HR connection.
     *
     * @return BelongsTo<HrCity, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(HrCity::class, 'city_id');
    }

    /**
     * The center ids of the row, ascending. Needs `centers` loaded.
     *
     * @return list<int>
     */
    public function centerIds(): array
    {
        return array_values($this->centers->map(fn (ProposalLocationCenter $center): int => $center->center_id)->all());
    }

    /**
     * The sectors this row covers (contracts.md §7, §12.5). Written only
     * by SyncLocationSectors (Y-17), which is their one writer.
     *
     * @return BelongsToMany<Sector, $this>
     */
    public function sectors(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'proposal_location_sector')->withTimestamps();
    }

    /**
     * Files attached to this row, the twin of `Project::media()`.
     * MediaOwnerObserver removes them with the row: `media.mediable_id`
     * carries no foreign key.
     *
     * @return MorphMany<Media, $this>
     */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    /**
     * The owner assignment that stands right now, loadable for a whole list.
     * The twin of `Project::ownerAssignment()`, on the row's own field.
     *
     * @return MorphOne<Assignment, $this>
     */
    public function ownerAssignment(): MorphOne
    {
        return $this->morphOne(Assignment::class, 'assignable')->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->where('field', 'responsible_employee_id')->where('status', '!=', AssignmentStatus::Superseded->value),
        );
    }

    /**
     * The owner assignment this place stands for: the one raised when its
     * responsible changed (Y-16, D-93), so the banner, the bell and "mark as
     * seen" all see the same pending request.
     */
    public function currentOwnerAssignment(): ?Assignment
    {
        return $this->currentAssignment('responsible_employee_id');
    }

    /**
     * Where the row is, for every list and card: the program, the city and
     * the centers it runs from, or "Field work" for a city-wide row (D-88).
     * The twin of `Project::locationLabel()` and the project's name.
     *
     * Reads only loaded relations and the in-memory HR lookup, so a list of
     * rows costs no query per row. Load `city`, `program` and `centers`.
     */
    public function label(): string
    {
        $city = $this->city->name ?? __('common.unknown_city');
        $program = $this->program_id === null ? null : $this->program?->name;
        $place = $program === null ? $city : $program.' · '.$city;

        if ($this->city_wide) {
            return $place.' · '.__('proposals.location_field_work');
        }

        $centers = array_filter(array_map(
            fn (int $centerId): ?string => HrCenter::remembered($centerId)?->name,
            $this->centerIds(),
        ));

        return $centers === [] ? $place : $place.' · '.implode('، ', $centers);
    }

    /**
     * The place this row delivers at (D-75): the city, the program and either
     * field work (D-88), its centre (D-90) or "centre not set" (D-82).
     *
     * Two rows of two proposals may stand at one place (D-77), and a report
     * template names a place, not a row. Load `centers`.
     */
    public function place(): ReportPlace
    {
        // The program is cast the way MealCoverage::responsibleForLocation()
        // casts it, so one row never produces two different place keys.
        return new ReportPlace($this->city_id, (int) $this->program_id, $this->centerIds()[0] ?? null, (bool) $this->city_wide);
    }

    /**
     * What a list calls this row: its proposal's name, since a row is of
     * exactly one proposal (D-93) and the register "names its proposal
     * first" (Y-16). `label()` says where it is; the two read together as
     * "<proposal> / <programme> · <city> · <centre>".
     *
     * Load `proposal`; a row whose proposal is gone falls back to its place.
     */
    public function headline(): string
    {
        return $this->proposal?->name ?? $this->label();
    }

    /**
     * Whether work at this center is still ahead: not stopped, not ended, and
     * its proposal not rejected (spec 2026-12-09 §6.2). The SQL twin is the
     * `open()` scope.
     */
    public function isOpen(): bool
    {
        $this->loadMissing(['proposal', 'centers']);
        $proposal = $this->proposal;

        if ($proposal === null || in_array($proposal->status, [ProposalStatus::Rejected, ProposalStatus::FinalReports, ProposalStatus::Completed], true)) {
            return false;
        }

        if ($this->hasStopped()) {
            return false;
        }

        // A period only runs out once the donor approved: a center still in the pipeline stays open.
        if (in_array($proposal->status, [ProposalStatus::Approved, ProposalStatus::Active], true)) {
            $end = $proposal->periodEnd();

            return $end === null || $end->gte(CarbonImmutable::today());
        }

        return true;
    }

    /**
     * Where the center stands on a day, read from facts — never stored (spec
     * 2026-12-09 §6.2). The SQL twins are the `running()`, `stopped()` and
     * `open()` scopes, and LocationPeriodTest keeps both in step.
     *
     * In order: the proposal (not funded; in final reports or completed),
     * an explicit stop, the responsible's answer, MEAL's template, then the
     * period itself.
     */
    public function state(?CarbonImmutable $on = null): LocationState
    {
        $on = ($on ?? CarbonImmutable::today())->startOfDay();
        $this->loadMissing(['proposal', 'centers', 'ownerAssignment']);
        $status = $this->proposal?->status;

        if ($status === null || ! $status->isApprovedByDonor()) {
            return LocationState::NotFunded;
        }

        if (in_array($status, [ProposalStatus::FinalReports, ProposalStatus::Completed], true)) {
            return LocationState::Ended;
        }

        if ($this->hasStopped($on)) {
            return LocationState::Stopped;
        }

        if ($this->isOwnerRejected()) {
            return LocationState::Declined;
        }

        if ($this->isWaitingForResponsible()) {
            return LocationState::WaitingForResponsible;
        }

        if ($this->isWaitingForTemplate()) {
            return LocationState::WaitingForTemplate;
        }

        $windows = $this->windows();

        foreach ($windows as [$start, $end]) {
            if (($start === null || $start->lte($on)) && ($end === null || $end->gte($on))) {
                return LocationState::Running;
            }
        }

        foreach ($windows as [$start]) {
            if ($start !== null && $start->gt($on)) {
                return LocationState::NotStarted;
            }
        }

        return LocationState::Ended;
    }

    /**
     * Whether the center runs on a day (today by default).
     */
    public function isRunning(?CarbonImmutable $on = null): bool
    {
        // A paused center (HR deactivated its center, D-66) still reads Running,
        // but its work does not run (spec 2026-12-09 §6.2).
        return $this->state($on) === LocationState::Running && ! $this->isPaused();
    }

    /**
     * Whether the center was stopped before a day: the row's own stop date,
     * or, for a row with HR centers, every one of its centers stopped.
     * Running through the stop date itself, stopped from the day after.
     */
    public function hasStopped(?CarbonImmutable $on = null): bool
    {
        $on = ($on ?? CarbonImmutable::today())->startOfDay();
        $this->loadMissing('centers');
        $stops = $this->centers->isNotEmpty()
            ? $this->centers->map(fn (ProposalLocationCenter $center): ?CarbonImmutable => $center->stopped_on)->all()
            : [$this->stopped_on];

        foreach ($stops as $stop) {
            if ($stop === null || $stop->gte($on)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the responsible has not accepted the center yet. A refusal is
     * not waiting: it is `isOwnerRejected()`.
     */
    public function isWaitingForResponsible(): bool
    {
        $this->loadMissing('ownerAssignment');
        $status = $this->ownerAssignment?->status;

        return $status !== AssignmentStatus::Acknowledged && $status !== AssignmentStatus::Rejected;
    }

    /**
     * Whether MEAL has not confirmed the center's report template yet
     * (`ConfirmReportTemplate` records it once with `markTemplateConfirmed()`).
     */
    public function isWaitingForTemplate(): bool
    {
        return $this->template_confirmed_at === null;
    }

    /**
     * Record, once, that MEAL confirmed the report template of this center.
     */
    public function markTemplateConfirmed(): void
    {
        if ($this->template_confirmed_at !== null) {
            return;
        }

        // A query, not save(): only the first confirmation counts, even under
        // a race, and a save on a just-created row would re-raise the
        // responsible's acceptance (HasAssignments syncs on wasRecentlyCreated).
        $now = now();
        static::query()->whereKey($this->getKey())->whereNull('template_confirmed_at')->update(['template_confirmed_at' => $now]);
        $this->setAttribute('template_confirmed_at', static::query()->whereKey($this->getKey())->value('template_confirmed_at') ?? $now);
        $this->syncOriginalAttribute('template_confirmed_at');
    }

    /**
     * The first day the center runs: its own joined date, else the
     * proposal's start. With HR centers, the earliest of theirs; null when
     * one of them has no date at all.
     */
    public function periodStart(): ?CarbonImmutable
    {
        $starts = array_column($this->windows(), 0);

        if (in_array(null, $starts, true)) {
            return null;
        }

        return collect($starts)->sort()->first();
    }

    /**
     * The last day the center runs: its own stop date, else the proposal's
     * end. With HR centers, the latest of theirs; null when one of them has
     * no end at all.
     */
    public function periodEnd(): ?CarbonImmutable
    {
        $ends = array_column($this->windows(), 1);

        if (in_array(null, $ends, true)) {
            return null;
        }

        return collect($ends)->sort()->last();
    }

    /**
     * The window of one HR center of this row, or of the row itself when the
     * center is null or not on the row (field work, centre not set).
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public function periodForCenter(?int $centerId): array
    {
        $this->loadMissing(['proposal', 'centers']);
        $center = $centerId === null ? null : $this->centers->first(fn (ProposalLocationCenter $one): bool => $one->center_id === $centerId);

        return $center === null
            ? $this->window($this->joined_on, $this->stopped_on)
            : $this->window($center->joined_on, $center->stopped_on);
    }

    /**
     * Where this center is seen: its card in the Centers section of its
     * proposal (spec 2026-12-09 §6.3).
     */
    public function url(): string
    {
        return self::urlFor((int) $this->proposal_id, (int) $this->id);
    }

    /**
     * The link to a center's card, without loading the center: the
     * proposal's page (by its slug, read once per request for a whole list)
     * with the `#center-{id}` anchor the Centers section opens on.
     */
    public static function urlFor(int $proposalId, int $locationId): string
    {
        $proposal = (new Proposal)->newFromBuilder(['id' => $proposalId]);

        return route('proposals.show', $proposal).'#center-'.$locationId;
    }

    /**
     * The window of each HR center, or of the row when it has none.
     *
     * @return list<array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>
     */
    private function windows(): array
    {
        $this->loadMissing(['proposal', 'centers']);

        if ($this->centers->isEmpty()) {
            return [$this->window($this->joined_on, $this->stopped_on)];
        }

        return array_values($this->centers->map(fn (ProposalLocationCenter $center): array => $this->window($center->joined_on, $center->stopped_on))->all());
    }

    /**
     * One window: the joined date or the proposal's start, and the earlier of
     * the stop date and the proposal's end.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function window(?CarbonImmutable $joinedOn, ?CarbonImmutable $stoppedOn): array
    {
        $proposalEnd = $this->proposal?->periodEnd();
        $end = match (true) {
            $stoppedOn !== null && $proposalEnd !== null => $stoppedOn->lt($proposalEnd) ? $stoppedOn : $proposalEnd,
            default => $stoppedOn ?? $proposalEnd,
        };

        return [$joinedOn ?? $this->proposal?->periodStart(), $end];
    }

    /**
     * How this row is named wherever a record is listed by name — the
     * sidebar's recently used records, for one (Y-16).
     *
     * Its proposal's name, which is what the Projects screen and the row's
     * own page call it (`headline()`).
     */
    public function activityLabel(): string
    {
        $this->loadMissing(['proposal', 'city', 'program', 'centers']);

        return $this->headline();
    }

    /**
     * Where the center stands on its way to running, for a badge; null when
     * nothing is pending: awaiting funding (the proposal is submitted to the
     * donor), awaiting the responsible's answer, or awaiting MEAL's template.
     */
    public function fundingState(): ?string
    {
        $this->loadMissing(['proposal', 'ownerAssignment']);
        $proposalStatus = $this->proposal?->status;

        if ($proposalStatus?->isApprovedByDonor() !== true) {
            return $proposalStatus === ProposalStatus::Submitted ? 'awaiting_funding' : null;
        }

        if ($this->isOwnerRejected()) {
            return null;
        }

        if ($this->isWaitingForResponsible()) {
            return 'awaiting_owner';
        }

        return $this->isWaitingForTemplate() ? 'funded_awaiting_template' : null;
    }

    /**
     * Whether the employee responsible for this row has rejected the
     * appointment, which blocks every change to it (Y-16, D-93).
     *
     * The twin of `Project::isOwnerRejected()`, on the row's own assignment.
     */
    public function isOwnerRejected(): bool
    {
        return $this->ownerAssignment?->status === AssignmentStatus::Rejected;
    }

    /**
     * Whether the row's non-report work is paused (D-66, W-02): one of its
     * own centers exists and HR has deactivated it. A city-wide row has no
     * center and is never paused. Needs `centers` loaded.
     */
    public function isPaused(): bool
    {
        if ($this->city_wide) {
            return false;
        }

        $inactive = HrCenter::inactiveIds();

        return array_intersect($this->centerIds(), $inactive) !== [];
    }

    /**
     * The ids of every paused place: a row whose own centre HR has
     * deactivated (D-66). Read once per render, the twin of
     * `Project::pausedIds()`.
     *
     * @return list<int>
     */
    public static function pausedIds(): array
    {
        $inactive = HrCenter::inactiveIds();

        if ($inactive === []) {
            return [];
        }

        return array_values(static::query()
            ->where('city_wide', false)
            ->whereHas('centers', fn (Builder $center) => $center->whereIn('center_id', $inactive))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * The HR employee responsible for this row.
     */
    public function ownerEmployeeId(): ?int
    {
        return $this->responsible_employee_id;
    }

    /**
     * The program a row belongs to, without loading the row. The twin of
     * `Project::programIdFor()`.
     */
    public static function programIdFor(mixed $locationId): ?int
    {
        $programId = $locationId === null ? null : static::query()->whereKey($locationId)->value('program_id');

        return $programId === null ? null : (int) $programId;
    }

    /**
     * The HR employee who owns a row, without loading it. The twin of
     * `Project::ownerEmployeeIdFor()`.
     */
    public static function ownerEmployeeIdFor(mixed $locationId): ?int
    {
        $ownerId = $locationId === null ? null : static::query()->whereKey($locationId)->value('responsible_employee_id');

        return $ownerId === null ? null : (int) $ownerId;
    }

    /**
     * Rows still being delivered.
     *
     * @param  Builder<static>  $query
     */
    /**
     * Only the rows whose work is paused: one of their own centres HR has
     * deactivated (D-66), the twin of `Project::paused()`. A city-wide row
     * is field work (D-88) and is never paused by a centre.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function paused(Builder $query): void
    {
        $inactive = HrCenter::inactiveIds();

        if ($inactive === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('city_wide', false)
            ->whereHas('centers', fn (Builder $center) => $center->whereIn('center_id', $inactive));
    }

    /**
     * Leave out rows whose work is paused: a centre HR has deactivated
     * (D-66), the twin of `Project::notPaused()`. A city-wide row is field
     * work (D-88) and is never paused by a centre.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function notPaused(Builder $query): void
    {
        $inactive = HrCenter::inactiveIds();

        if ($inactive === []) {
            return;
        }

        $query->whereDoesntHave('centers', fn (Builder $center) => $center->whereIn('center_id', $inactive));
    }

    /**
     * Centers whose work is still ahead: the SQL twin of `isOpen()`. The
     * proposal is neither rejected nor past delivery, its period has not run
     * out, and the center is not stopped.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $day = CarbonImmutable::today()->toDateString();
        $closed = [ProposalStatus::Rejected->value, ProposalStatus::FinalReports->value, ProposalStatus::Completed->value];

        $query->whereExists(fn ($proposal) => $proposal->selectRaw('1')
            ->from('proposals as open_p')
            ->whereColumn('open_p.id', 'proposal_locations.proposal_id')
            ->whereNotIn('open_p.status', $closed)
            // A period only runs out once the donor approved: a center still in the pipeline stays open.
            ->where(fn ($period) => $period
                ->whereNotIn('open_p.status', [ProposalStatus::Approved->value, ProposalStatus::Active->value])
                ->orWhereRaw('coalesce(open_p.extended_date_end, open_p.actual_date_end, open_p.planned_date_end) is null')
                ->orWhereRaw('coalesce(open_p.extended_date_end, open_p.actual_date_end, open_p.planned_date_end) >= ?', [$day])))
            ->whereNot(fn (Builder $stopped) => $this->stopped($stopped, CarbonImmutable::today()));
    }

    /**
     * Centers running on a day (today by default): the SQL twin of
     * `isRunning()`. The proposal is approved or active, the responsible
     * accepted, MEAL confirmed the template, and one window — an HR center's,
     * or the row's own when it has none — holds the day.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function running(Builder $query, ?CarbonImmutable $on = null): void
    {
        $day = ($on ?? CarbonImmutable::today())->toDateString();
        $start = 'coalesce(%s.joined_on, run_p.actual_date_begin, run_p.planned_date_begin)';
        $holds = fn (string $table): string => sprintf('(%1$s is null or %1$s <= ?)', sprintf($start, $table));

        $this->notPaused($query);

        $query->whereNotNull('proposal_locations.template_confirmed_at')
            ->whereHas('ownerAssignment', fn (Builder $assignment) => $assignment->where('status', AssignmentStatus::Acknowledged->value))
            ->whereExists(fn ($proposal) => $proposal->selectRaw('1')
                ->from('proposals as run_p')
                ->whereColumn('run_p.id', 'proposal_locations.proposal_id')
                ->whereIn('run_p.status', [ProposalStatus::Approved->value, ProposalStatus::Active->value])
                ->whereRaw('(coalesce(run_p.extended_date_end, run_p.actual_date_end, run_p.planned_date_end) is null or coalesce(run_p.extended_date_end, run_p.actual_date_end, run_p.planned_date_end) >= ?)', [$day])
                ->where(fn ($window) => $window
                    ->where(fn ($row) => $row
                        ->whereNotExists(fn ($center) => $center->selectRaw('1')->from('proposal_location_centers as run_c0')->whereColumn('run_c0.proposal_location_id', 'proposal_locations.id'))
                        ->whereRaw($holds('proposal_locations'), [$day])
                        ->where(fn ($stop) => $stop->whereNull('proposal_locations.stopped_on')->orWhere('proposal_locations.stopped_on', '>=', $day)))
                    ->orWhereExists(fn ($center) => $center->selectRaw('1')
                        ->from('proposal_location_centers as run_c')
                        ->whereColumn('run_c.proposal_location_id', 'proposal_locations.id')
                        ->whereRaw($holds('run_c'), [$day])
                        ->where(fn ($stop) => $stop->whereNull('run_c.stopped_on')->orWhere('run_c.stopped_on', '>=', $day)))));
    }

    /**
     * Centers stopped before a day (today by default): the SQL twin of
     * `hasStopped()`. A row with no HR center by its own stop date; a row
     * with HR centers once every one of them is stopped.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function stopped(Builder $query, ?CarbonImmutable $on = null): void
    {
        $day = ($on ?? CarbonImmutable::today())->toDateString();

        $query->where(fn (Builder $either) => $either
            ->where(fn (Builder $row) => $row
                ->whereDoesntHave('centers')
                ->whereNotNull('proposal_locations.stopped_on')
                ->where('proposal_locations.stopped_on', '<', $day))
            ->orWhere(fn (Builder $row) => $row
                ->whereHas('centers')
                ->whereDoesntHave('centers', fn (Builder $center) => $center->where(fn (Builder $open) => $open->whereNull('stopped_on')->orWhere('stopped_on', '>=', $day)))));
    }

    /**
     * Centers whose report template MEAL has not confirmed yet.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function waitingForTemplate(Builder $query): void
    {
        $query->whereNull('proposal_locations.template_confirmed_at');
    }

    /**
     * The row's responsible is asked to acknowledge being put in charge
     * (Y-17): the row is the writer now, so the request is raised here and
     * nowhere else. Until Y-17 the project asked and the mirror copied the
     * answer onto the row.
     *
     * @return list<string>
     */
    public function assignmentFields(): array
    {
        return ['responsible_employee_id'];
    }

    /**
     * The row's own activities. The row records no created / updated /
     * deleted event of its own — `SaveProposal` records the set's change for
     * the whole proposal — but it IS the subject of the activities its
     * actions write by hand (`location.*`), so it answers the recorder.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     * @param  array<string, mixed>  $properties
     */
    public function recordActivity(string $event, array $changes = [], array $properties = []): ?Activity
    {
        return app(ActivityRecorder::class)->record($this, $event, $changes, $properties);
    }

    public function activityModule(): string
    {
        return 'locations';
    }

    public function activityProgramId(): ?int
    {
        return $this->program_id === null ? null : (int) $this->program_id;
    }

    /**
     * @return list<string>
     */
    public function activityEmployeeFields(): array
    {
        return ['responsible_employee_id'];
    }

    public function activityParent(): (Model&TracksActivity)|null
    {
        return $this->proposal;
    }

    /**
     * Row-level hooks record nothing on the proposal: SaveProposal records
     * the set's change once, with counts.
     */
    protected function parentActivityEvent(string $hook): ?string
    {
        return null;
    }
}
