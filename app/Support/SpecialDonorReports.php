<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\DonorReports\ComposeDonorReport;
use App\Enums\ProposalKind;
use App\Enums\ProposalStatus;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the special donor report builder may offer (2026-12-09): a program,
 * then its Active proposals of a real donor, then the months their grants
 * cover up to the last finished month.
 *
 * - Active means `status = Active` only (owner decision), of the project
 *   kind (not payroll), a donor that is not internal, and visible to the user through
 *   ComposeDonorReport::visibleProposals().
 * - A proposal belongs to a program through its location rows; its centers in
 *   a special report are only the rows of the chosen program.
 */
final class SpecialDonorReports
{
    /** The parts a special report can show, in page order. */
    public const PARTS = ['indicators', 'narratives', 'files', 'finance'];

    /**
     * @return Builder<Proposal>
     */
    public static function activeProposals(User $user): Builder
    {
        return app(ComposeDonorReport::class)->visibleProposals($user)
            ->where('proposals.status', ProposalStatus::Active)
            ->where('proposals.kind', ProposalKind::Project)
            ->whereHas('donor', fn (Builder $donor) => $donor->where('is_internal', false));
    }

    /**
     * Every active program, plus any program an Active proposal runs in,
     * with how many Active proposals the user can build a report on.
     *
     * @return Collection<int, array{id: int, name: string, active: int}>
     */
    public static function programs(User $user): Collection
    {
        /** @var Collection<int, int> $counts */
        $counts = DB::table('proposal_locations')
            ->whereIn('proposal_id', self::activeProposals($user)->select('proposals.id'))
            ->whereNotNull('program_id')
            ->groupBy('program_id')
            ->selectRaw('program_id, count(distinct proposal_id) as active')
            ->pluck('active', 'program_id');

        return Program::query()
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhereIn('id', $counts->keys()->all()))
            ->orderByName()
            ->get(['id', 'name_en', 'name_ar'])
            ->map(fn (Program $program): array => [
                'id' => (int) $program->id,
                'name' => $program->name,
                'active' => (int) ($counts[$program->id] ?? 0),
            ])
            ->values();
    }

    /**
     * The program's Active proposals, each with why it cannot be used yet
     * (a lang key under donor_reports.special.blocked), or null.
     *
     * @return Collection<int, array{proposal: Proposal, blocked: string|null}>
     */
    public static function proposals(User $user, int $programId): Collection
    {
        return self::activeProposals($user)
            ->whereHas('locations', fn (Builder $rows) => $rows->where('program_id', $programId))
            ->with(['donor:id,name', 'donorProposals:id,proposal_id,donor_id,external_project_number', 'locations.city', 'locations.program', 'locations.centers'])
            ->orderBy('proposals.name')
            ->get()
            ->map(fn (Proposal $proposal): array => [
                'proposal' => $proposal,
                'blocked' => match (true) {
                    $proposal->lacksGrantDates() => 'special.blocked.no_grant_dates',
                    $proposal->donorProposals->isEmpty() => 'special.blocked.no_agreement',
                    default => null,
                },
            ])
            ->values();
    }

    /**
     * The months the chosen proposals cover: from the earliest grant start to
     * the latest grant end, never past the last finished month. Null when no
     * month has finished yet.
     *
     * @param  Collection<int, Proposal>  $proposals
     * @return array{start: string, end: string}|null
     */
    public static function window(Collection $proposals): ?array
    {
        $dated = $proposals->reject(fn (Proposal $proposal): bool => $proposal->lacksGrantDates());

        if ($dated->isEmpty()) {
            return null;
        }

        $start = $dated->map(fn (Proposal $proposal): string => $proposal->actual_date_begin->format('Y-m'))->min();
        $end = min(
            $dated->map(fn (Proposal $proposal): string => $proposal->effectiveDateEnd()->format('Y-m'))->max(),
            self::lastFinishedMonth(),
        );

        return $start > $end ? null : ['start' => $start, 'end' => $end];
    }

    /**
     * The proposal's location rows that belong to the program.
     *
     * @return list<int>
     */
    public static function locationIds(Proposal $proposal, int $programId): array
    {
        return array_values($proposal->locations
            ->filter(fn (ProposalLocation $row): bool => (int) $row->program_id === $programId)
            ->map(fn (ProposalLocation $row): int => (int) $row->id)
            ->all());
    }

    public static function lastFinishedMonth(): string
    {
        return CarbonImmutable::today()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }
}
