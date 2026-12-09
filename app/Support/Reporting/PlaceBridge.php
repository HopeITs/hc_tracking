<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Answers "which place?" and "which row?" for report templates and targets
 * (D-74, D-85, D-93, contracts.md §12.4). It began as the one wave 4 class
 * allowed to read `projects`; Y-18 dropped that table, and every answer now
 * comes from the location rows and the place columns.
 */
final class PlaceBridge
{
    /**
     * The location rows of the proposals being confirmed that sit at the
     * template's place, locked in id order (Y-17): activation belongs to the
     * row.
     *
     * @param  list<int>  $proposalIds
     * @return \Illuminate\Database\Eloquent\Collection<int, ProposalLocation>
     */
    public function rowsForConfirmation(ReportTemplate $template, array $proposalIds): \Illuminate\Database\Eloquent\Collection
    {
        $ids = $this->rowsAtPlace($template, $proposalIds)->modelKeys();

        return ProposalLocation::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * The same rows, unlocked, for a page that only reads them (the template
     * page says which place holds the confirmation back).
     *
     * @param  list<int>  $proposalIds
     * @return \Illuminate\Database\Eloquent\Collection<int, ProposalLocation>
     */
    public function rowsAtPlace(ReportTemplate $template, array $proposalIds): \Illuminate\Database\Eloquent\Collection
    {
        $place = $template->place();

        return ProposalLocation::query()->whereIn('proposal_id', $proposalIds)
            ->where('city_id', $place->cityId)->where('program_id', $place->programId)
            ->with('centers')->orderBy('id')->get()
            ->filter(fn (ProposalLocation $row): bool => $place->isUnset()
                || ($place->cityWide ? $row->city_wide : $row->centers->contains('center_id', $place->centerId)))
            ->values();
    }

    /**
     * The confirmed templates that cover one location row (Y-17): the row
     * twin of templateIdsOfProject(), for the months a widened row needs.
     *
     * @return list<int>
     */
    public function templateIdsOfRow(ProposalLocation $row): array
    {
        if ($row->program_id === null) {
            return [];
        }

        $ids = [];

        foreach ($this->placesOfRow($row) as $place) {
            $ids = [...$ids, ...ReportTemplate::query()
                ->where('city_id', $place->cityId)
                ->where('program_id', $place->programId)
                ->where('city_wide', $place->cityWide)
                ->where('center_id', $place->centerId)
                ->whereHas('proposals', fn ($query) => $query->whereKey($row->proposal_id))
                ->pluck('id')
                ->all()];
        }

        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * The place of a target, read from its own columns (Y-08, D-85). Null for
     * a target with no place and for a shared target (D-90).
     */
    public function placeOfTarget(PlanIndicator $target): ?ReportPlace
    {
        return $target->place();
    }

    /**
     * Whether the target reports at the place: its own place, or a shared
     * target (D-90) of a row that lists the place's center.
     */
    public function targetCoversPlace(PlanIndicator $target, ReportPlace $place): bool
    {
        return $target->coversPlace($place);
    }

    /**
     * Whether the target is shared (D-90): reached together by every center of
     * its proposal's location row. Such a target has no single place.
     */
    public function isSharedTarget(PlanIndicator $target): bool
    {
        return $target->all_centers;
    }

    /**
     * The beneficiaries of a proposal target's location row (D-25; Y-17 moved
     * them onto the row), the source of a `fixed` line's denominator.
     */
    public function targetBeneficiariesOf(PlanIndicator $target): ?int
    {
        $locationId = $target->getAttribute('proposal_location_id');

        if ($locationId === null || $target->source_type !== 'proposal') {
            return null;
        }

        $value = ProposalLocation::query()->whereKey($locationId)->value('target_beneficiaries');

        return $value === null ? null : (int) $value;
    }

    /**
     * One place per row and center, one city-wide place for a city-wide row
     * and one unset place for a row with neither. A row with no program
     * (waiting for HR) has no place yet and is left out.
     *
     * @return list<ReportPlace>
     */
    public function placesOfProposal(Proposal $proposal): array
    {
        return $this->placesOfRows(
            $proposal->locations()->whereNotNull('program_id')->with('centers')->orderBy('sort')->orderBy('id')->get(),
        );
    }

    /**
     * placesOfProposal() for many proposals at once, in two queries.
     *
     * @param  list<int>  $proposalIds
     * @return array<int, list<ReportPlace>> proposal id => its places
     */
    public function placesOfProposals(array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }

        $rows = ProposalLocation::query()->whereIn('proposal_id', $proposalIds)->whereNotNull('program_id')
            ->with('centers')->orderBy('sort')->orderBy('id')->get()->groupBy('proposal_id');

        return array_map(fn (int $proposalId): array => $this->placesOfRows($rows->get($proposalId, collect())), array_combine($proposalIds, $proposalIds));
    }

    /**
     * The places of one location row (the launch command pre-fills one row
     * at a time). None while the row has no program.
     *
     * @return list<ReportPlace>
     */
    public function placesOfRow(ProposalLocation $row): array
    {
        if ($row->program_id === null) {
            return [];
        }

        $row->loadMissing('centers');

        return $this->placesOfRows(collect([$row]));
    }

    /**
     * The place an old `?center=<project id>` or `?project=<project id>` link
     * meant (Y-05), read through the frozen `project_redirects` (Y-18,
     * contracts §7): the first place of the row that project became. Null
     * when no redirect names it.
     */
    public function placeOfProject(int $projectId): ?ReportPlace
    {
        $locationId = DB::table('project_redirects')->where('project_id', $projectId)->value('proposal_location_id');
        $row = $locationId === null ? null : ProposalLocation::query()->find((int) $locationId);

        return $row === null ? null : ($this->placesOfRow($row)[0] ?? null);
    }

    /**
     * The location row each template reports for, in a fixed number of
     * queries: the first row (lowest id) of one of its proposals at its
     * place. A template whose centre is not set (D-82) matches any row of
     * its proposals in its city and program, as MonthlyReportPreparers reads
     * it. Y-18: this replaced the template's legacy project.
     *
     * @param  iterable<ReportTemplate>  $templates
     * @return array<int, ProposalLocation|null> template id => row
     */
    public function rowsFor(iterable $templates): array
    {
        $templates = collect($templates)->keyBy('id');
        $result = $templates->map(fn (ReportTemplate $template): ?ProposalLocation => null)->all();

        if ($templates->isEmpty()) {
            return $result;
        }

        $links = DB::table('proposal_report_template')->whereIn('report_template_id', $templates->keys()->all())->get(['report_template_id', 'proposal_id']);
        $rows = ProposalLocation::query()
            ->with('centers')
            ->whereIn('proposal_id', $links->pluck('proposal_id')->unique()->all())
            ->orderBy('id')
            ->get();

        foreach ($templates as $id => $template) {
            $place = $template->place();
            $proposalIds = $links->where('report_template_id', $id)->pluck('proposal_id')->map(fn (mixed $value): int => (int) $value)->all();

            $result[$id] = $rows->first(fn (ProposalLocation $row): bool => in_array($row->proposal_id, $proposalIds, true)
                && $row->city_id === $place->cityId
                && $row->program_id === $place->programId
                && match (true) {
                    $place->cityWide => $row->city_wide,
                    $place->centerId !== null => $row->centers->contains('center_id', $place->centerId),
                    default => true,
                });
        }

        return $result;
    }

    /**
     * The location row one template reports for: see rowsFor().
     */
    public function rowFor(ReportTemplate $template): ?ProposalLocation
    {
        return $this->rowsFor([$template])[$template->id] ?? null;
    }

    /**
     * @param  Collection<int, ProposalLocation>  $rows  with `centers` loaded
     * @return list<ReportPlace>
     */
    private function placesOfRows(Collection $rows): array
    {
        $places = [];

        foreach ($rows as $row) {
            $cityId = $row->city_id;
            $programId = (int) $row->program_id;

            if ($row->city_wide) {
                $places[] = new ReportPlace($cityId, $programId, null, true);
            } elseif ($row->centers->isEmpty()) {
                $places[] = new ReportPlace($cityId, $programId, null, false);
            } else {
                foreach ($row->centers as $center) {
                    $places[] = new ReportPlace($cityId, $programId, $center->center_id, false);
                }
            }
        }

        return $places;
    }
}
