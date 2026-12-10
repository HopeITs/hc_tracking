<?php

declare(strict_types=1);

namespace App\Actions\ReportTemplates;

use App\Enums\CollectionFrequency;
use App\Enums\LineSchedule;
use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Events\ProposalStatusChanged;
use App\Events\ReportTemplateConfirmed;
use App\Models\HrEmployee;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalLocationCenter;
use App\Models\ProposalStatusNote;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * MEAL confirms pending lines of a center's report template (contracts.md
 * §12.4, D-04b, D-39, D-41; spec 2026-12-09 §6.2).
 *
 * One transaction, locking the template, then the centers (location rows)
 * of the confirmed lines' proposals at its place, then those proposals:
 * every selected line must belong to the template (a foreign id rejects the
 * batch as not found), still be `pending`, have a library-linked target and,
 * on `library_default`, a library frequency with automatic months. At least
 * one line must be confirmed once done. The first confirmation moves the
 * template to `confirmed`.
 *
 * A center can start reporting once its proposal is funded and its
 * responsible accepted it (LocationState); a center that is not funded,
 * declined, still waiting for its responsible, or stopped refuses the whole
 * batch with the reason. Each center still waiting for its template is
 * marked confirmed (`markTemplateConfirmed()`, the template gate of a
 * running center), and its proposal moves `approved → active` once every
 * open center of it has its template confirmed. On a center already past
 * that gate the newly confirmed lines record `report_template.lines_added`
 * (proposals and month range) for the owner instead. Nothing is
 * retroactive. On the first confirmation ReportTemplateConfirmed (which
 * generates the monthly reports) fires after the commit.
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

    /**
     * The states that keep a center from reporting: its proposal is not
     * funded, its responsible has not accepted it, or it was stopped.
     */
    private const RefusingStates = [
        LocationState::NotFunded,
        LocationState::Declined,
        LocationState::WaitingForResponsible,
        LocationState::Stopped,
    ];

    public function __construct(private PlaceBridge $places) {}

    /**
     * Whether a template at this place can be confirmed for the center: its
     * proposal is funded, its responsible accepted it, and neither the row
     * nor the place's HR center on it is stopped. Load `proposal`, `centers`
     * and `ownerAssignment` on a list of rows first.
     */
    public static function acceptsCenter(ProposalLocation $row, ReportPlace $place): bool
    {
        return ! in_array(self::stateAt($row, $place), self::RefusingStates, true);
    }

    /**
     * The center's state as the template at this place sees it: stopped as
     * soon as its own HR center is, even while the row's other centers run.
     */
    private static function stateAt(ProposalLocation $row, ReportPlace $place): LocationState
    {
        $center = $place->centerId === null ? null : $row->centers->first(fn (ProposalLocationCenter $one): bool => $one->center_id === $place->centerId);

        return $center?->hasStopped() === true ? LocationState::Stopped : $row->state();
    }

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
            $place = $locked->place();
            // The centers of the confirmed lines' proposals at the template's
            // place are what is checked and marked here: the template gate
            // is theirs.
            $rows = $this->places->rowsForConfirmation($locked, $proposalIds)->load(['proposal', 'centers', 'ownerAssignment']);

            foreach ($rows as $row) {
                $reason = $this->blockingReason($row, $place);

                if ($reason !== null) {
                    throw ValidationException::withMessages(['template' => $reason]);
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

            $started = $rows->filter(fn (ProposalLocation $row): bool => $row->isWaitingForTemplate())->values();

            foreach ($started as $row) {
                $row->markTemplateConfirmed();
            }

            foreach ($started->map(fn (ProposalLocation $row): int => (int) $row->proposal_id)->unique()->sort()->values() as $proposalId) {
                $this->activateProposal($proposalId);
            }

            if ($started->isEmpty() && $lines->isNotEmpty()) {
                $row = $rows->first() ?? $this->places->rowFor($locked);
                $ends = ($rows->isNotEmpty() ? $rows : collect([$row]))
                    ->filter()
                    ->map(fn (ProposalLocation $one): ?CarbonImmutable => $this->periodEndAt($one, $place))
                    ->filter();
                $this->recordLinesAdded($locked, $lines, $row?->id, $ends->isEmpty() ? null : $ends->max());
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
        $place = $template->place();
        $rows = $this->places->rowsAtPlace($template, $proposalIds)->loadMissing(['proposal', 'ownerAssignment']);
        $blocked = [];

        foreach ($rows as $row) {
            $reason = $this->blockingReason($row, $place);
            $proposal = $proposals->get($row->proposal_id);

            if ($reason !== null && $proposal instanceof Proposal) {
                $blocked[] = [
                    'reason' => $reason,
                    'proposal' => $proposal,
                    'row' => $row,
                    'awaitingEmployeeId' => $this->awaitingResponsible($row),
                ];
            }
        }

        return $blocked;
    }

    /**
     * Why a center of the template holds the confirmation back, or null when
     * it can start reporting, named so the MEAL Manager knows what to fix:
     * it waits for its responsible to accept (or for another one after a
     * refusal), its proposal is not funded, or it was stopped (the row, or
     * the HR center of the template on it).
     */
    private function blockingReason(ProposalLocation $row, ReportPlace $place): ?string
    {
        $state = self::stateAt($row, $place);

        if (! in_array($state, self::RefusingStates, true)) {
            return null;
        }

        $label = $row->loadMissing(['city', 'program', 'centers'])->label();

        if (! in_array($state, [LocationState::WaitingForResponsible, LocationState::Declined], true)) {
            return __('report_templates.confirm_blocked.status', ['place' => $label, 'status' => $state->label()]);
        }

        if ($row->responsible_employee_id === null) {
            return __('report_templates.confirm_blocked.no_responsible', ['place' => $label]);
        }

        $name = HrEmployee::query()->find($row->responsible_employee_id, HrEmployee::NameColumns)->name ?? '#'.$row->responsible_employee_id;

        return $state === LocationState::Declined
            ? __('report_templates.confirm_blocked.declined', ['place' => $label, 'name' => $name])
            : __('report_templates.confirm_blocked.not_accepted', ['place' => $label, 'name' => $name]);
    }

    /**
     * The responsible a center still waits on to accept, or null (no
     * responsible, a refusal, an answer already given, or a proposal not
     * funded yet).
     */
    private function awaitingResponsible(ProposalLocation $row): ?int
    {
        return $row->responsible_employee_id !== null && $row->state() === LocationState::WaitingForResponsible
            ? (int) $row->responsible_employee_id
            : null;
    }

    /**
     * Move the proposal `approved → active` once none of its open centers
     * is still waiting for its template: one note, one event, and nothing
     * when a center has yet to be confirmed or the proposal has already
     * moved. A stopped center, or one whose period has run out, holds
     * nothing back.
     */
    private function activateProposal(int $proposalId): void
    {
        $proposal = Proposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();

        if ($proposal->status !== ProposalStatus::Approved) {
            return;
        }

        if ($proposal->locations()->open()->waitingForTemplate()->exists()) {
            return;
        }

        $proposal->status = ProposalStatus::Active;
        $proposal->save();

        ProposalStatusNote::query()->create([
            'proposal_id' => $proposal->id,
            'status' => ProposalStatus::Active,
            'context' => __('proposals.activated_with_report_template'),
            'date' => today()->toDateString(),
            'changed_by' => Auth::id(),
            'is_correction' => false,
        ]);

        ProposalStatusChanged::dispatch($proposal->id, ProposalStatus::Approved, ProposalStatus::Active, Auth::user()?->id);
    }

    /**
     * The last day the template reports for at this center: the window of
     * its HR center, or the row's own period for field work and a center
     * not set.
     */
    private function periodEndAt(ProposalLocation $row, ReportPlace $place): ?CarbonImmutable
    {
        return $place->centerId !== null ? $row->periodForCenter($place->centerId)[1] : $row->periodEnd();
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
     * Tell the owner of a running center which proposals the new lines come
     * from and the months they cover (`report_template.lines_added`).
     *
     * @param  Collection<int, ReportTemplateLine>  $lines
     * @param  int|null  $locationId  the row the template reports for (oversight reads it)
     * @param  CarbonImmutable|null  $rowEnd  the latest last day of those centers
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
