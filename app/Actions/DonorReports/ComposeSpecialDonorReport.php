<?php

declare(strict_types=1);

namespace App\Actions\DonorReports;

use App\Enums\ReportingPeriod;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\User;
use App\Support\DonorReportPeriods;
use App\Support\MonthlyReportGenerator;
use App\Support\SpecialDonorReports;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Compose a special donor report (2026-12-09): one program, several Active
 * proposals of one donor, any months inside their grants, and the parts,
 * indicators and centers the person chose. Read-only; it saves nothing.
 *
 * The snapshot is `schema_version` 2: one v1 block per proposal (built by
 * ComposeDonorReport::snapshot on the program's locations only) plus the
 * settings, so Regenerate can build it again. A part that is off is absent
 * from every block; `available` counts what each block had before that.
 * Activities go with the Indicators part.
 */
final class ComposeSpecialDonorReport
{
    public function __construct(private readonly ComposeDonorReport $composer) {}

    /**
     * @param  list<int|string>  $proposalIds  in tick order
     * @param  array{parts?: list<string>, hidden_indicators?: array<int|string, list<int>>, hidden_centers?: array<int|string, list<int>>}  $settings
     * @param  bool  $clipMonths  Regenerate: keep the saved months, cut to the grants as they are now
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function handle(User $actor, int $programId, array $proposalIds, string $fromMonth, string $toMonth, array $settings, bool $clipMonths = false): array
    {
        Gate::forUser($actor)->authorize('reports.aggregate');

        $proposals = $this->proposals($actor, $programId, $proposalIds);
        $parts = $this->parts($actor, $settings['parts'] ?? []);

        if ($clipMonths && ($window = SpecialDonorReports::window(collect($proposals))) !== null) {
            $fromMonth = max($fromMonth, $window['start']);
            $toMonth = min($toMonth, $window['end']);
        }

        [$from, $to] = $this->months($proposals, $fromMonth, $toMonth);
        $hiddenIndicators = $this->idLists($settings['hidden_indicators'] ?? []);
        $hiddenCenters = $this->idLists($settings['hidden_centers'] ?? []);
        $program = Program::query()->find($programId, ['id', 'name_en', 'name_ar']);

        return [
            'schema_version' => 2,
            'kind' => 'special',
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
            'generated_by' => $actor->id,
            'program' => ['id' => $programId, 'name' => $program?->name],
            'period' => [
                'type' => ReportingPeriod::Custom->value,
                'start' => $from->toDateString(),
                'end' => $to->endOfMonth()->toDateString(),
                'months' => array_map(fn (CarbonImmutable $month): string => $month->format('Y-m'), MonthlyReportGenerator::monthsBetween($from, $to->endOfMonth())),
            ],
            'settings' => [
                'parts' => $parts,
                'hidden_indicators' => $hiddenIndicators,
                'hidden_centers' => $hiddenCenters,
            ],
            'proposals' => array_values(array_map(
                fn (Proposal $proposal): array => $this->block($proposal, $actor, $programId, $from, $to, $parts, $hiddenIndicators[$proposal->id] ?? [], $hiddenCenters[$proposal->id] ?? []),
                $proposals,
            )),
        ];
    }

    /**
     * The ticked proposals, re-loaded and checked: Active, in the program,
     * with grant dates and an agreement, and all of one donor.
     *
     * @param  list<int|string>  $proposalIds
     * @return list<Proposal>
     */
    private function proposals(User $actor, int $programId, array $proposalIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $proposalIds)));

        if ($ids === []) {
            throw ValidationException::withMessages(['proposalIds' => __('donor_reports.special.choose_proposal')]);
        }

        $found = SpecialDonorReports::activeProposals($actor)
            ->whereKey($ids)
            ->whereHas('locations', fn ($rows) => $rows->where('program_id', $programId))
            ->with(['donor', 'donorProposals', 'locations'])
            ->get()
            ->keyBy('id');
        $proposals = [];

        foreach ($ids as $id) {
            $proposal = $found->get($id);

            if ($proposal === null || $proposal->lacksGrantDates() || $proposal->donorProposals->isEmpty()) {
                // Named only when the person may see the proposal at all.
                $name = $proposal?->name ?? $this->composer->visibleProposals($actor)->whereKey($id)->value('name') ?? '#'.$id;

                throw ValidationException::withMessages(['proposalIds' => __('donor_reports.special.proposal_not_eligible', ['name' => $name])]);
            }

            $proposals[] = $proposal;
        }

        if (count(array_unique(array_map(fn (Proposal $proposal): int => (int) $proposal->donor_id, $proposals))) > 1) {
            throw ValidationException::withMessages(['proposalIds' => __('donor_reports.special.other_donor')]);
        }

        return $proposals;
    }

    /**
     * @param  list<string>  $parts
     * @return list<string>
     */
    private function parts(User $actor, array $parts): array
    {
        $chosen = array_values(array_filter(
            SpecialDonorReports::PARTS,
            fn (string $part): bool => in_array($part, $parts, true) && ($part !== 'finance' || $actor->can('funding-agreements.view')),
        ));

        if ($chosen === []) {
            throw ValidationException::withMessages(['parts' => __('donor_reports.special.choose_part')]);
        }

        return $chosen;
    }

    /**
     * @param  list<Proposal>  $proposals
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} first days of the first and last month
     */
    private function months(array $proposals, string $fromMonth, string $toMonth): array
    {
        $window = SpecialDonorReports::window(collect($proposals));
        $valid = fn (string $month): bool => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1;

        if ($window === null || ! $valid($fromMonth) || ! $valid($toMonth) || $fromMonth > $toMonth || $fromMonth < $window['start'] || $toMonth > $window['end']) {
            throw ValidationException::withMessages(['fromMonth' => __('donor_reports.special.months_outside')]);
        }

        return [CarbonImmutable::createFromFormat('!Y-m', $fromMonth), CarbonImmutable::createFromFormat('!Y-m', $toMonth)];
    }

    /**
     * One proposal's v1 block on the program's chosen centers, clipped to its
     * own grant, with hidden rows and switched-off parts removed.
     *
     * @param  list<string>  $parts
     * @param  list<int>  $hiddenIndicators
     * @param  list<int>  $hiddenCenters
     * @return array<string, mixed>
     */
    private function block(Proposal $proposal, User $actor, int $programId, CarbonImmutable $from, CarbonImmutable $to, array $parts, array $hiddenIndicators, array $hiddenCenters): array
    {
        $locationIds = array_values(array_diff(SpecialDonorReports::locationIds($proposal, $programId), $hiddenCenters));
        $grantStart = $proposal->actual_date_begin->format('Y-m');
        $grantEnd = $proposal->effectiveDateEnd()->format('Y-m');
        $first = max($from->format('Y-m'), $grantStart);
        $last = min($to->format('Y-m'), $grantEnd);

        if ($first > $last) {
            $block = $this->composer->snapshot($proposal, ReportingPeriod::Custom, $from, $to->endOfMonth(), $actor, []);
            $block['period']['months'] = [];
            $block['outside_grant'] = true;

            if (array_key_exists('finance', $block)) {
                $block['finance'] = [];
            }
        } else {
            $window = DonorReportPeriods::window($proposal, ReportingPeriod::Custom, $first, $last);
            $block = $this->composer->snapshot($proposal, ReportingPeriod::Custom, $window['start'], $window['end'], $actor, $locationIds);
        }

        $block['centers_chosen'] = count($locationIds);

        // A custom report shows only what was reported in its months: an indicator without a figure in them is left out.
        $hasFigure = fn (array $row): bool => ($row['period']['value'] ?? null) !== null || ($row['period']['numerator'] ?? null) !== null;

        foreach (['indicators', 'historical'] as $section) {
            $block[$section] = array_values(array_filter($block[$section], $hasFigure));
        }

        $block['indicator_choices'] = array_values(array_map(
            fn (array $row): array => ['id' => (int) $row['indicator_id'], 'code' => $row['code'], 'name' => $row['name']],
            [...$block['indicators'], ...$block['historical']],
        ));

        foreach (['indicators', 'historical'] as $section) {
            $block[$section] = array_values(array_filter($block[$section], fn (array $row): bool => ! in_array((int) $row['indicator_id'], $hiddenIndicators, true)));
        }

        // A hidden indicator is not named in the warnings either.
        $shownTargets = [];

        foreach ([...$block['indicators'], ...$block['historical']] as $row) {
            foreach ($row['centers'] as $center) {
                $shownTargets[(int) ($center['plan_indicator_id'] ?? 0)] = true;
            }
        }

        $block['completeness']['missing_denominator'] = array_values(array_filter(
            $block['completeness']['missing_denominator'] ?? [],
            fn (array $gap): bool => isset($shownTargets[(int) ($gap['plan_indicator_id'] ?? 0)]),
        ));

        // What each part holds once the hidden indicators are left out.
        $block['available'] = [
            'indicators' => count($block['indicators']) + count($block['historical']),
            'narratives' => count($block['narratives']),
            'files' => count($block['files']),
            'finance' => count($block['finance'] ?? []),
        ];

        if (! in_array('indicators', $parts, true)) {
            unset($block['indicators'], $block['historical'], $block['activities']);
        }

        foreach (['narratives', 'files', 'finance'] as $part) {
            if (! in_array($part, $parts, true)) {
                unset($block[$part]);
            }
        }

        return $block;
    }

    /**
     * @param  array<int|string, mixed>  $lists
     * @return array<int, list<int>>
     */
    private function idLists(array $lists): array
    {
        $clean = [];

        foreach ($lists as $key => $ids) {
            $values = array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));

            if ($values !== []) {
                $clean[(int) $key] = $values;
            }
        }

        return $clean;
    }
}
