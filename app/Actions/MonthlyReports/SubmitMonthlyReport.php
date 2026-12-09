<?php

declare(strict_types=1);

namespace App\Actions\MonthlyReports;

use App\Enums\ActivityStatus;
use App\Enums\DonorAttribution;
use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportEntryKind;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Support\MealCoverage;
use App\Support\MonthlyReportGuard;
use App\Support\MonthlyReportLineBuilder;
use App\Support\MonthlyReportMirrors;
use App\Support\MonthlyReportPeriods;
use App\Support\MonthlyReportSupportingFiles;
use App\Support\Reporting\BeneficiaryLayout;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Submit a draft (contracts §13 Workflow, §13.1 items 2 and 5, D-07, D-08):
 * not before the month's last working day, not while the nearest earlier
 * month with lines is unsubmitted, and only with every manager line filled
 * (MEAL lines are exempt), every row of the beneficiaries table filled and
 * the required evidence attached, and only where the place has a MEAL
 * officer to receive it (Rami's answers, 2026-12-04). No partial
 * submit. Mirrors missing a row are
 * created, and every mirror moves to `reviewed`.
 *
 * A sent report is a new version: the earlier return to the center and the
 * MEAL Manager's return note are cleared (their history stays in the
 * activity log), and the beneficiaries layout is snapshotted if no save did
 * it yet, so template changes never reshape a sent report.
 */
final class SubmitMonthlyReport
{
    public function __construct(private MonthlyReportMirrors $mirrors) {}

    public function handle(MonthlyReport $report, MonthlyReportStatus $expectedStatus): MonthlyReport
    {
        return DB::transaction(function () use ($report, $expectedStatus): MonthlyReport {
            $locked = MonthlyReportGuard::lock($report, $expectedStatus, 'submit');
            if (MealCoverage::officerForPlace($locked->template->place()) === null) {
                throw ValidationException::withMessages(['status' => __('monthly_reports.approval.no_officer')]);
            }

            $reason = MonthlyReportPeriods::for($locked->template)->canSubmit($locked);

            if ($reason !== null) {
                throw ValidationException::withMessages(['status' => $reason]);
            }

            $attribution = MonthlyReportLineBuilder::attributionOf($locked->template);
            $lines = $locked->lines()->with(['libraryIndicator', 'shares.mirror', 'shares.planIndicator.indicator'])->get();

            $incomplete = $lines->contains(fn (MonthlyReportLine $line): bool => $line->entered_by !== IndicatorCollector::Meal
                && ! self::isFilled($line, $attribution));

            if ($incomplete) {
                throw ValidationException::withMessages(['lines' => __('monthly_reports.value_required')]);
            }

            SaveMonthlyReportFieldValues::ensureRequiredFilled($locked);

            if ($locked->beneficiary_layout === null) {
                $locked->forceFill(['beneficiary_layout' => BeneficiaryLayout::forReport($locked)]);
            }

            self::ensureBeneficiaries($locked);
            self::ensureEvidence($locked);

            self::dropInactiveNarrative($locked);

            $actorId = (int) Auth::id();

            Activity::withoutRecording(fn () => $lines->each(fn (MonthlyReportLine $line) => $this->mirrors->sync($locked, $line->shares, $actorId, createMissing: true)));

            $locked->fill([
                'status' => MonthlyReportStatus::Submitted,
                'submitted_at' => now(),
                'submitted_by' => $actorId,
                'prepared_by' => $locked->prepared_by ?? $actorId,
                'officer_approved_at' => null,
                'officer_approved_by' => null,
                'manager_returned_at' => null,
                'manager_returned_by' => null,
                'manager_return_reason' => null,
                'returned_at' => null,
                'returned_by' => null,
                'return_reason' => null,
            ])->save();

            $this->mirrors->moveTo($locked, CarbonImmutable::today());

            return $locked;
        });
    }

    /**
     * The sent report shows only the questions and fields that were active
     * when it was sent (user decision 2026-12-09): the draft's answers to a
     * question switched off (or deleted) and its values of an extra field
     * removed (or deleted) are dropped. Active ones are never touched, and a
     * report already sent keeps what it had when sent.
     */
    private static function dropInactiveNarrative(MonthlyReport $report): void
    {
        $report->answers()
            ->where(fn (Builder $answer) => $answer->whereNull('report_template_question_id')
                ->orWhereHas('question', fn (Builder $question) => $question->where('is_active', false)))
            ->delete();

        $report->fieldValues()
            ->where(fn (Builder $value) => $value->whereNull('report_template_field_id')
                ->orWhereHas('field', fn (Builder $field) => $field->whereNotNull('removed_from')))
            ->delete();
    }

    /**
     * Every row of the beneficiaries table is filled (zero counts as filled).
     */
    private static function ensureBeneficiaries(MonthlyReport $report): void
    {
        $saved = $report->beneficiaries()->get(['kind', 'age_group'])->map(fn ($row): string => $row->kind->value.'|'.$row->age_group)->all();
        $needed = collect(BeneficiaryLayout::rows(BeneficiaryLayout::forReport($report)))->map(fn (array $row): string => $row['kind']->value.'|'.$row['age_group']);

        if ($needed->diff($saved)->isNotEmpty()) {
            throw ValidationException::withMessages(['beneficiaries' => __('monthly_reports.beneficiaries_required')]);
        }
    }

    /**
     * Required evidence (D-42, contracts §13): every Completed or Conducted
     * activity entry carries a file, and the report carries supporting files
     * for the whole report (MonthlyReportSupportingFiles): at least one, and
     * one of each kind its template names.
     */
    private static function ensureEvidence(MonthlyReport $report): void
    {
        /** @var Collection<int, MonthlyReportFile> $files */
        $files = $report->files()->get(['id', 'monthly_report_line_id', 'monthly_report_activity_entry_id', 'evidence_type_id']);

        $finishedWithoutFile = $report->activityEntries()
            ->whereIn('status', [ActivityStatus::Completed->value, ActivityStatus::Conducted->value])
            ->whereDoesntHave('files')
            ->exists();

        if ($finishedWithoutFile) {
            throw ValidationException::withMessages(['activities' => __('monthly_reports.activity_evidence_required')]);
        }

        $supporting = MonthlyReportSupportingFiles::status($report, $files);

        if ($supporting['missing']->isNotEmpty()) {
            $separator = app()->getLocale() === 'ar' ? '، ' : ', ';

            throw ValidationException::withMessages(['files' => __('monthly_reports.supporting_file_kinds_required', [
                'types' => $supporting['missing']->map(fn (EvidenceType $type): string => $type->localizedName())->implode($separator),
            ])]);
        }

        if (! $supporting['hasFile']) {
            throw ValidationException::withMessages(['files' => __('monthly_reports.supporting_file_required')]);
        }
    }

    /**
     * Whether a line carries its figures: the line itself in `shared`, every
     * share in `split`. Also used by ValidateMonthlyReport for MEAL lines.
     */
    public static function isFilled(MonthlyReportLine $line, DonorAttribution $attribution): bool
    {
        $kind = MonthlyReportEntryKind::for($line->libraryIndicator);

        if ($attribution === DonorAttribution::Shared) {
            return $kind->isFilled($line->value, $line->numerator, $line->not_measured);
        }

        return $line->shares->every(fn (MonthlyReportLineShare $share): bool => $kind->isFilled($share->value, $share->numerator, $share->not_measured));
    }
}
