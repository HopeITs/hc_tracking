<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Actions\Locations\ActivateLocation;
use App\Enums\CollectionFrequency;
use App\Enums\LineSchedule;
use App\Enums\ProjectStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Events\ReportTemplateConfirmed;
use App\Models\HrEmployee;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Support\Reporting\PlaceBridge;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * MEAL confirms pending lines of a project's report template (contracts.md
 * §12.4, D-04b, D-39, D-41).
 *
 * One transaction, locking the template then the project: every selected
 * line must belong to the template (a foreign id rejects the batch as not
 * found), still be `pending`, have a library-linked target and, on
 * `library_default`, a library frequency with automatic months. At least one
 * line must be confirmed once done. The first confirmation moves the template
 * to `confirmed`. An `approved` project is then activated through Team A's
 * ActivateLocation in the same transaction (this action never writes a
 * project or proposal status); on an `active` project the newly confirmed
 * lines record `report_template.lines_added` (proposals and month range) for
 * the owner instead. Nothing is retroactive. Notifications,
 * LocationActivated and, on the first confirmation, ReportTemplateConfirmed
 * (which generates the monthly reports) fire after the commit.
 */
final class ConfirmReportTemplate
{
    /**
     * Library frequencies that are never due on `library_default`: MEAL must
     * choose `selected_months` or `once_after_months`.
     */
    public const FrequenciesNeedingMonths = [
        CollectionFrequency::PerSeason,
        CollectionFrequency::BaselineEndline,
        CollectionFrequency::OneTime,
    ];

    public function __construct(private ActivateLocation $activateLocation, private PlaceBridge $places) {}

    /**
     * @param  list<int>  $lineIds
     *
     * @throws ModelNotFoundException<ReportTemplateLine> when a line is not on this template
     * @throws ValidationException
     */
    public function handle(ReportTemplate $template, array $lineIds): ReportTemplate
    {
        $lineIds = array_values(array_unique(array_map(intval(...), $lineIds)));

        $confirmed = DB::transaction(function () use ($template, $lineIds): ReportTemplate {
            $locked = ReportTemplate::query()->whereKey($template->getKey())->lockForUpdate()->firstOrFail();

            Gate::authorize('manage', $locked);

            if ($locked->city_wide && ! $locked->fillers()->where('is_main', true)->exists()) {
                throw ValidationException::withMessages(['fillers' => __('template_talk.fillers.main_required_to_confirm')]);
            }

            $lines = $this->lockLines($locked, $lineIds);
            $this->ensureConfirmable($lines);
            $proposalIds = array_values($lines->pluck('planIndicator')->filter(fn ($target): bool => $target->source_type === 'proposal')
                ->pluck('source_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
            // Y-17: activation belongs to the location row, so the rows of
            // the template's proposals at its place are what is checked and
            // activated here.
            $rows = $this->places->rowsForConfirmation($locked, $proposalIds);
            foreach ($rows as $row) {
                if (! in_array($row->status, [ProjectStatus::Approved, ProjectStatus::Active], true)) {
                    throw ValidationException::withMessages(['template' => $this->notApprovedReason($row)]);
                }
            }

            if ($lines->isEmpty() && ! $locked->lines()->where('status', ReportTemplateLineStatus::Confirmed)->exists()) {
                throw ValidationException::withMessages(['lines' => __('report_templates.confirm_at_least_one')]);
            }

            $now = now();
            $actorId = Auth::id();

            foreach ($lines as $line) {
                $line->forceFill([
                    'status' => ReportTemplateLineStatus::Confirmed,
                    'confirmed_at' => $now,
                    'confirmed_by' => $actorId,
                ])->save();
            }

            $wasConfirmed = $locked->isConfirmed();
            if (! $wasConfirmed) {
                $locked->forceFill([
                    'status' => ReportTemplateStatus::Confirmed,
                    'confirmed_at' => $now,
                    'confirmed_by' => $actorId,
                ])->save();

                ReportTemplateConfirmed::dispatch($locked->id);
            }

            if ($wasConfirmed && $lines->isNotEmpty()) {
                ReportTemplateConfirmed::dispatch($locked->id);
            }

            $activated = false;
            foreach ($rows as $row) {
                if ($row->status === ProjectStatus::Approved) {
                    $this->activateLocation->handle($row, 'template_confirmation');
                    $activated = true;
                }
            }

            if (! $activated && $lines->isNotEmpty()) {
                $row = $rows->first() ?? $this->places->rowFor($locked);
                $end = $rows->isNotEmpty() ? $rows->max('end_date') : $row?->end_date;
                $this->recordLinesAdded($locked, $lines, $row?->id, $end);
            }

            return $locked;
        });

        $template->refresh();

        return $confirmed;
    }

    /**
     * The places of the template's proposals that would refuse a
     * confirmation now, each with why and the proposal where it is fixed:
     * read before anyone clicks, so the page can say it up front.
     *
     * `awaitingEmployeeId` is the responsible who has not answered yet (the
     * page offers to remind them); null when nobody can be reminded.
     *
     * @return list<array{reason: string, proposal: Proposal, row: ProposalLocation, awaitingEmployeeId: int|null}>
     */
    public function blockingPlaces(ReportTemplate $template): array
    {
        $proposals = $template->proposals()->get()->keyBy('id');
        $proposalIds = array_values(array_map(intval(...), $proposals->keys()->all()));

        return array_values($this->places->rowsAtPlace($template, $proposalIds)
            ->reject(fn (ProposalLocation $row): bool => in_array($row->status, [ProjectStatus::Approved, ProjectStatus::Active], true))
            ->map(fn (ProposalLocation $row): array => [
                'reason' => $this->notApprovedReason($row),
                'proposal' => $proposals->get($row->proposal_id),
                'row' => $row,
                'awaitingEmployeeId' => $this->awaitingResponsible($row),
            ])
            ->all());
    }

    /**
     * The responsible a draft place still waits on to accept, or null (no
     * responsible, a refusal, or an answer already given).
     */
    private function awaitingResponsible(ProposalLocation $row): ?int
    {
        $row->loadMissing('ownerAssignment');

        return $row->status === ProjectStatus::Draft
            && $row->responsible_employee_id !== null
            && ! $row->isOwnerRejected()
            && ! $row->isAssignmentAcknowledged('responsible_employee_id')
                ? (int) $row->responsible_employee_id
                : null;
    }

    /**
     * Why a place of the template holds the confirmation back, named so the
     * MEAL Manager knows what to fix: a draft place waits for its responsible
     * to accept (or for another one after a refusal), even on an approved
     * proposal (ApproveLocationFromProposal).
     */
    private function notApprovedReason(ProposalLocation $row): string
    {
        $place = $row->loadMissing(['city', 'program', 'centers', 'ownerAssignment'])->label();
        $isWaitingForResponsible = $row->status === ProjectStatus::Draft
            && ($row->isOwnerRejected() || ! $row->isAssignmentAcknowledged('responsible_employee_id'));

        if (! $isWaitingForResponsible) {
            return __('report_templates.confirm_blocked.status', ['place' => $place, 'status' => $row->status->label()]);
        }

        if ($row->responsible_employee_id === null) {
            return __('report_templates.confirm_blocked.no_responsible', ['place' => $place]);
        }

        $name = HrEmployee::query()->find($row->responsible_employee_id, HrEmployee::NameColumns)->name ?? '#'.$row->responsible_employee_id;

        return $row->isOwnerRejected()
            ? __('report_templates.confirm_blocked.declined', ['place' => $place, 'name' => $name])
            : __('report_templates.confirm_blocked.not_accepted', ['place' => $place, 'name' => $name]);
    }

    /**
     * The selected lines of this template, locked in id order. Any id that is
     * not one of the template's lines rejects the whole batch.
     *
     * @param  list<int>  $lineIds
     * @return Collection<int, ReportTemplateLine>
     */
    private function lockLines(ReportTemplate $template, array $lineIds): Collection
    {
        if ($lineIds === []) {
            return new Collection;
        }

        $lines = $template->lines()
            ->whereKey($lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->with('planIndicator:id,source_type,source_id,indicator_id', 'planIndicator.indicator:id,library_indicator_id', 'planIndicator.indicator.libraryIndicator:id,frequency')
            ->get();

        if ($lines->count() !== count($lineIds)) {
            throw (new ModelNotFoundException)->setModel(ReportTemplateLine::class, array_values(array_diff($lineIds, $lines->modelKeys())));
        }

        return $lines;
    }

    /**
     * Every selected line must still be pending, library-linked and, on the
     * library schedule, automatically due. Nothing is written otherwise.
     *
     * @param  Collection<int, ReportTemplateLine>  $lines
     *
     * @throws ValidationException
     */
    private function ensureConfirmable(Collection $lines): void
    {
        foreach ($lines as $line) {
            if ($line->status !== ReportTemplateLineStatus::Pending) {
                throw ValidationException::withMessages(['template' => __('report_templates.stale')]);
            }

            $library = $line->planIndicator?->indicator?->libraryIndicator;

            if ($library === null) {
                throw ValidationException::withMessages(["lines.{$line->id}" => __('report_templates.link_library_first')]);
            }

            if ($line->schedule === LineSchedule::LibraryDefault && in_array($library->frequency, self::FrequenciesNeedingMonths, true)) {
                throw ValidationException::withMessages(["lines.{$line->id}" => __('report_templates.choose_measurement_months')]);
            }
        }
    }

    /**
     * Tell the owner of an active place which proposals the new lines come
     * from and the months they cover (`report_template.lines_added`).
     *
     * @param  Collection<int, ReportTemplateLine>  $lines
     * @param  int|null  $locationId  the row the template reports for (oversight reads it)
     * @param  CarbonImmutable|null  $rowEnd  the latest end date of those rows
     */
    private function recordLinesAdded(ReportTemplate $template, Collection $lines, ?int $locationId, ?CarbonImmutable $rowEnd): void
    {
        $proposalIds = $lines
            ->map(fn (ReportTemplateLine $line): ?int => $line->planIndicator?->source_type === 'proposal' ? $line->planIndicator->source_id : null)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $proposalNames = $proposalIds === [] ? [] : Proposal::query()
            ->whereKey($proposalIds)
            ->orderBy('id')
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();

        $from = $lines->min(fn (ReportTemplateLine $line): string => $line->effective_from->format('Y-m'));
        $to = $lines->contains(fn (ReportTemplateLine $line): bool => $line->effective_to === null)
            ? $rowEnd?->format('Y-m') ?? $from
            : $lines->max(fn (ReportTemplateLine $line): string => $line->effective_to?->format('Y-m') ?? '');

        $template->recordActivity('report_template.lines_added', properties: [
            'location_id' => $locationId,
            'line_ids' => $lines->modelKeys(),
            'proposal_ids' => array_values(array_map(intval(...), $proposalIds)),
            'proposals' => array_values($proposalNames),
            'from_month' => $from,
            'to_month' => $to,
        ]);
    }
}
