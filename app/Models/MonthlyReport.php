<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasSlug;
use App\Concerns\RecordsActivity;
use App\Enums\MonthlyReportStatus;
use App\Notifications\TracksActivity;
use App\Support\MealCoverage;
use App\Support\MonthlyReportNames;
use Carbon\CarbonImmutable;
use Database\Factories\MonthlyReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One template's report for one month (contracts §13, D-76). Its lines come
 * from the confirmed report template; its figures reach `reports` as
 * mirrors, one per line share, so PlanIndicator::achievedValue() stays the
 * one achievement definition. Status moves only through the T17A actions.
 *
 * @property int $id
 * @property string $slug
 * @property int $report_template_id
 * @property CarbonImmutable $period
 * @property MonthlyReportStatus $status
 * @property int|null $prepared_by
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $submitted_by
 * @property CarbonImmutable|null $validated_at
 * @property int|null $validated_by
 * @property CarbonImmutable|null $returned_at
 * @property int|null $returned_by
 * @property string|null $return_reason
 * @property CarbonImmutable|null $revised_due_on the deadline set when the report was returned after its own one passed
 * @property CarbonImmutable|null $seen_by_meal_at
 * @property bool $updates_risks whether the report carries the optional "Update risks" line
 * @property array{people_reached: bool, age_groups: list<string>|null}|null $beneficiary_layout the beneficiaries table's rows, snapshotted at its first save
 * @property CarbonImmutable|null $officer_approved_at when the MEAL officer approved it: it now waits for the MEAL Manager
 * @property int|null $officer_approved_by
 * @property CarbonImmutable|null $manager_returned_at when the MEAL Manager last sent it back to the MEAL officer
 * @property int|null $manager_returned_by
 * @property string|null $manager_return_reason
 * @property CarbonImmutable|null $program_manager_seen_at
 * @property int|null $program_manager_seen_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'report_template_id',
    'period',
    'status',
    'prepared_by',
    'submitted_at',
    'submitted_by',
    'validated_at',
    'validated_by',
    'returned_at',
    'returned_by',
    'return_reason',
    'revised_due_on',
    'seen_by_meal_at',
    'updates_risks',
    'officer_approved_at',
    'officer_approved_by',
    'manager_returned_at',
    'manager_returned_by',
    'manager_return_reason',
    'program_manager_seen_at',
    'program_manager_seen_by',
])]
class MonthlyReport extends Model implements TracksActivity
{
    /** @use HasFactory<MonthlyReportFactory> */
    use HasFactory, HasSlug, RecordsActivity;

    /**
     * Mirror the column default so a report that has not been round-tripped
     * through the database still reports its status under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'updates_risks' => false,
    ];

    /**
     * "report-{template id}-2026-10" (Y-03 slice 3: no project in it). Slugs
     * are set on create only, so the "project-slug-2026-10" of a report made
     * before Y-03 never changes and its URL keeps working.
     */
    protected function slugSource(): string
    {
        return 'report-'.$this->report_template_id.'-'.$this->period->format('Y-m');
    }

    /**
     * @return BelongsTo<ReportTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ReportTemplate::class, 'report_template_id');
    }

    /**
     * @return HasMany<MonthlyReportLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(MonthlyReportLine::class);
    }

    /**
     * @return HasMany<MonthlyReportActivityEntry, $this>
     */
    public function activityEntries(): HasMany
    {
        return $this->hasMany(MonthlyReportActivityEntry::class);
    }

    /**
     * @return HasMany<MonthlyReportReopenRequest, $this>
     */
    public function reopenRequests(): HasMany
    {
        return $this->hasMany(MonthlyReportReopenRequest::class);
    }

    /**
     * @return HasMany<MonthlyReportFieldValue, $this>
     */
    public function fieldValues(): HasMany
    {
        return $this->hasMany(MonthlyReportFieldValue::class);
    }

    /**
     * @return HasMany<MonthlyReportAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(MonthlyReportAnswer::class);
    }

    /**
     * The rows of the beneficiaries table that were filled.
     *
     * @return HasMany<MonthlyReportBeneficiary, $this>
     */
    public function beneficiaries(): HasMany
    {
        return $this->hasMany(MonthlyReportBeneficiary::class);
    }

    /**
     * The logframe risks this report answered (did it happen).
     *
     * @return HasMany<MonthlyReportRisk, $this>
     */
    public function riskEntries(): HasMany
    {
        return $this->hasMany(MonthlyReportRisk::class);
    }

    /**
     * Every evidence file of the report, its lines and its activity entries.
     *
     * @return HasMany<MonthlyReportFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(MonthlyReportFile::class);
    }

    /**
     * The `reports` rows mirroring this report's shares.
     *
     * @return HasMany<Report, $this>
     */
    public function mirrors(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    /**
     * The program manager's notes on the approved report, oldest first.
     *
     * @return HasMany<MonthlyReportNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(MonthlyReportNote::class)->orderBy('id');
    }

    /**
     * Which step of the two-step approval a report is at: with the center
     * (draft), with the MEAL officer, with the MEAL Manager, or approved.
     */
    public function approvalStep(): string
    {
        return match (true) {
            $this->status === MonthlyReportStatus::Draft => 'center',
            $this->status === MonthlyReportStatus::Validated => 'approved',
            $this->officer_approved_at !== null => 'manager',
            default => 'officer',
        };
    }

    /**
     * Sent reports that wait on this user's step of the two-step approval,
     * as MonthlyReportPolicy decides it (approveAsOfficer, validate):
     *
     * - officer step (no officer approval yet): the place's MEAL officer, or
     *   the MEAL Manager where he is the officer or the place has none (with
     *   the slot vacant, any MEAL role holder there);
     * - MEAL Manager step (the officer approved): the slot holder, or with
     *   the slot vacant any MEAL role holder, never the officer who approved.
     *
     * Super Admin acts on both steps everywhere. Never the preparer or the
     * submitter, never the General Manager.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function validatableBy(Builder $query, User $user): void
    {
        if (! $user->can('reports.approve') || $user->hasRole('General Manager')) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where('status', MonthlyReportStatus::Submitted)
            ->where(fn (Builder $own) => $own->whereNull('prepared_by')->orWhere('prepared_by', '!=', $user->id))
            ->where(fn (Builder $own) => $own->whereNull('submitted_by')->orWhere('submitted_by', '!=', $user->id));

        $manager = MealCoverage::mealManagerEmployeeId();
        $isSuperAdmin = $user->hasRole('Super Admin');
        $holdsSlot = $manager !== null && $user->employee_id === $manager;
        $mealWhileVacant = $manager === null && $user->hasRole('MEAL');

        $query->where(function (Builder $steps) use ($user, $manager, $isSuperAdmin, $holdsSlot, $mealWhileVacant): void {
            $steps->where(function (Builder $officerStep) use ($user, $manager, $isSuperAdmin, $holdsSlot, $mealWhileVacant): void {
                $officerStep->whereNull('officer_approved_at');

                if ($isSuperAdmin) {
                    return;
                }

                $officerStep->where(function (Builder $actsHere) use ($user, $manager, $holdsSlot, $mealWhileVacant): void {
                    $actsHere->whereIn('report_template_id', $holdsSlot
                        ? self::templatesWhereManagerIsOfficer((int) $manager)
                        : MealCoverage::scopeCoveredBy(ReportTemplate::query(), (int) $user->employee_id, includeUnassigned: $mealWhileVacant)->select('id'));

                    if ($holdsSlot || $mealWhileVacant) {
                        $actsHere->orWhereIn('id', self::reportsWhereOfficerStandsAside());
                    }
                });
            });

            if ($isSuperAdmin || $holdsSlot || $mealWhileVacant) {
                $steps->orWhere(fn (Builder $managerStep) => $managerStep->whereNotNull('officer_approved_at')
                    ->where(fn (Builder $other) => $other->whereNull('officer_approved_by')->orWhere('officer_approved_by', '!=', $user->id)));
            }
        });
    }

    /**
     * Whether the place's MEAL officer prepared or sent this report himself:
     * he may not approve his own work (MonthlyReportPolicy::mayApprove), so
     * the MEAL Manager acts as the officer instead and his approval is final.
     */
    public static function officerStandsAside(self $report, int $officerEmployeeId): bool
    {
        $own = array_values(array_filter([$report->prepared_by, $report->submitted_by]));

        return $own !== [] && User::query()->where('employee_id', $officerEmployeeId)->whereIn('id', $own)->exists();
    }

    /**
     * The reports at the officer step whose place officer stands aside
     * (officerStandsAside()). In a fixed number of queries.
     *
     * @return list<int>
     */
    private static function reportsWhereOfficerStandsAside(): array
    {
        $reports = self::query()->where('status', MonthlyReportStatus::Submitted)->whereNull('officer_approved_at')
            ->where(fn (Builder $own) => $own->whereNotNull('prepared_by')->orWhereNotNull('submitted_by'))
            ->with('template:id,city_id,program_id,center_id,city_wide')
            ->get(['id', 'report_template_id', 'prepared_by', 'submitted_by']);

        if ($reports->isEmpty()) {
            return [];
        }

        $manager = MealCoverage::mealManagerEmployeeId();
        $officers = MealCoverage::responsibleForPlaces($reports->pluck('template')->unique('id')->mapWithKeys(fn (ReportTemplate $template): array => [$template->id => $template->place()])->all());
        $usersByEmployee = User::query()->whereIn('employee_id', array_values(array_filter($officers)))->get(['id', 'employee_id'])
            ->groupBy('employee_id')->map(fn ($users): array => $users->pluck('id')->map(intval(...))->all());

        return array_values($reports->filter(function (self $report) use ($officers, $manager, $usersByEmployee): bool {
            $officer = $officers[$report->report_template_id] ?? null;

            return $officer !== null && $officer !== $manager
                && array_intersect($usersByEmployee->get($officer, []), array_filter([$report->prepared_by, $report->submitted_by])) !== [];
        })->pluck('id')->map(intval(...))->all());
    }

    /**
     * The templates with a report at the officer step whose place has the
     * MEAL Manager as its officer, or no active officer at all: there his own
     * approval is the final one (MonthlyReportPolicy::managerIsOfficer). Read
     * with MealCoverage::responsibleForPlaces(), the place officer then the
     * governorate's then the slot holder, in a fixed number of queries.
     *
     * @return list<int>
     */
    private static function templatesWhereManagerIsOfficer(int $manager): array
    {
        $templates = ReportTemplate::query()
            ->whereIn('id', self::query()->where('status', MonthlyReportStatus::Submitted)->whereNull('officer_approved_at')->select('report_template_id'))
            ->get(['id', 'city_id', 'program_id', 'center_id', 'city_wide']);
        $responsibles = MealCoverage::responsibleForPlaces($templates->mapWithKeys(fn (ReportTemplate $template): array => [$template->id => $template->place()])->all());

        return array_map(intval(...), array_keys(array_filter(
            $responsibles,
            fn (?int $responsible): bool => $responsible === null || $responsible === $manager,
        )));
    }

    /**
     * Whether the manager may still change the report.
     */
    public function isEditable(): bool
    {
        return $this->status->isEditable();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string|class-string>
     */
    protected function casts(): array
    {
        return [
            'report_template_id' => 'integer',
            'period' => 'date',
            'status' => MonthlyReportStatus::class,
            'prepared_by' => 'integer',
            'submitted_at' => 'datetime',
            'submitted_by' => 'integer',
            'validated_at' => 'datetime',
            'validated_by' => 'integer',
            'returned_at' => 'datetime',
            'returned_by' => 'integer',
            'revised_due_on' => 'date',
            'seen_by_meal_at' => 'datetime',
            'updates_risks' => 'boolean',
            'officer_approved_at' => 'datetime',
            'officer_approved_by' => 'integer',
            'manager_returned_at' => 'datetime',
            'manager_returned_by' => 'integer',
            'program_manager_seen_at' => 'datetime',
            'program_manager_seen_by' => 'integer',
            'beneficiary_layout' => 'array',
        ];
    }

    public function activityModule(): string
    {
        return 'monthly-reports';
    }

    /**
     * The template's program, read by id so nothing is lazy-loaded.
     */
    public function activityProgramId(): ?int
    {
        $templateId = $this->activityAttribute('report_template_id');
        $programId = $templateId === null ? null : ReportTemplate::query()->whereKey($templateId)->value('program_id');

        return $programId === null ? null : (int) $programId;
    }

    /**
     * "Proposals · Place · 2026-10", in English like every stored label
     * (MonthlyReportNames::label()): the proposals tell two reports of one
     * place and month apart. Read by template id, so nothing is lazy-loaded.
     */
    public function activityLabel(): string
    {
        $period = CarbonImmutable::parse($this->activityAttribute('period'));
        $template = ReportTemplate::query()->whereKey($this->activityAttribute('report_template_id'))->first();

        return $template === null ? $period->format('Y-m') : app(MonthlyReportNames::class)->label($template, $period);
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return [
            'status' => 'status_changed',
            'seen_by_meal_at' => 'seen_by_meal',
        ];
    }

    /**
     * Draft → submitted is the submission, submitted → validated the
     * validation, submitted → draft a return. A granted reopen (validated →
     * draft) is announced by the reopen decision, not here.
     */
    protected function activityEventForChange(string $field, mixed $old, mixed $new): ?string
    {
        $from = $old instanceof MonthlyReportStatus ? $old->value : $old;
        $to = $new instanceof MonthlyReportStatus ? $new->value : $new;

        return match (true) {
            $field === 'status' && $from === 'draft' && $to === 'submitted' => 'submitted',
            $field === 'status' && $from === 'submitted' && $to === 'validated' => 'validated',
            $field === 'status' && $from === 'submitted' && $to === 'draft' => 'returned',
            $field === 'seen_by_meal_at' => $old === null && $new !== null ? 'seen_by_meal' : null,
            default => null,
        };
    }
}
