<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\AnnualPlan;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\Indicator;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\Strategy;
use App\Models\Task;
use App\Models\UserNotification;
use App\Support\Locations\ProjectSuccessor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Where a notification or activity row leads. Returns null when the record
 * no longer exists, so the caller can say so instead of 404ing.
 */
final class SubjectLinks
{
    /**
     * Records fetched ahead by preload(), class => id => record, so a list
     * of links asks once per type instead of once per row.
     *
     * @var array<class-string<Model>, array<int, Model>>
     */
    private array $preloaded = [];

    /**
     * Successor rows fetched ahead by preload(), project id => row (null: none).
     *
     * @var array<int, ?ProposalLocation>
     */
    private array $successors = [];

    /**
     * Fetch every record routeFor() will look up for these ids, one query
     * per type, before a list draws its links.
     *
     * @param  array<string, list<int>>  $idsByType
     */
    public function preload(array $idsByType): void
    {
        foreach ($idsByType as $type => $ids) {
            $ids = array_values(array_unique(array_map(intval(...), $ids)));

            if ($ids === []) {
                continue;
            }

            if ($type === 'project') {
                $rows = app(ProjectSuccessor::class)->rowForMany($ids);

                foreach ($ids as $id) {
                    $this->successors[$id] = $rows[$id] ?? null;
                }

                continue;
            }

            $class = self::ShowRouteModels[$type] ?? null;

            if ($class === null) {
                continue;
            }

            $found = $class::query()->whereKey($ids)->get()->keyBy(fn (Model $record): int => (int) $record->getKey())->all();

            foreach ($ids as $id) {
                $this->preloaded[$class][$id] = $found[$id] ?? null;
            }
        }
    }

    /**
     * The types whose page is a show route bound to the record itself.
     *
     * @var array<string, class-string<Model>>
     */
    private const array ShowRouteModels = [
        'task' => Task::class,
        'proposal_location' => ProposalLocation::class,
        'program' => Program::class,
        'annual_plan' => AnnualPlan::class,
        'strategy' => Strategy::class,
        'proposal' => Proposal::class,
        'report' => Report::class,
        'monthly_report' => MonthlyReport::class,
        'donor' => Donor::class,
        'donor_proposal' => DonorProposal::class,
        'report_template' => ReportTemplate::class,
    ];

    public function urlFor(UserNotification $notification): ?string
    {
        $link = $notification->data['link'] ?? [];

        if (isset($link['route'])) {
            return route($link['route'], $link['parameters'] ?? []);
        }

        if ($notification->subject_type === null || $notification->subject_id === null) {
            return null;
        }

        return $this->urlForSubject($notification->subject_type, $notification->subject_id);
    }

    public function urlForSubject(string $type, int $id): ?string
    {
        $class = Relation::getMorphedModel($type);

        if ($class === null || ! $class::query()->whereKey($id)->exists()) {
            return null;
        }

        return $this->routeFor($type, $id);
    }

    /**
     * The page for a record, without checking it still exists. Records with
     * no page of their own lead to their directory.
     */
    public function routeFor(string $type, int $id): ?string
    {
        return match ($type) {
            'task' => $this->showRoute('tasks.show', Task::class, $id),
            // Y-16 (D-93): the page is the row's. A notification stored before
            // the backfill still names the project, which ProjectSuccessor
            // answers with the row that took it over (D-94); Y-18 freezes
            // those in `project_redirects`.
            'proposal_location' => $this->showRoute('projects.show', ProposalLocation::class, $id),
            'project' => $this->successorRoute($id),
            'program' => $this->showRoute('programs.show', Program::class, $id),
            'annual_plan' => $this->showRoute('annual-plans.show', AnnualPlan::class, $id),
            'strategy' => $this->showRoute('strategies.show', Strategy::class, $id),
            'proposal' => $this->showRoute('proposals.show', Proposal::class, $id),
            'report' => $this->showRoute('reports.show', Report::class, $id),
            'monthly_report' => $this->showRoute('monthly-reports.show', MonthlyReport::class, $id),
            'donor' => $this->showRoute('donors.show', Donor::class, $id),
            'donor_proposal' => $this->showRoute('funding-agreements.show', DonorProposal::class, $id),
            'report_template' => $this->showRoute('report-templates.show', ReportTemplate::class, $id),
            'donor_report' => $this->donorReportRoute($id),
            'risk' => route('risks.index'),
            'indicator' => $this->frameworkRoute(Indicator::query()->with('result.proposal')->find($id)),
            'library_indicator' => route('indicator-library.index', ['entry' => $id]),
            'plan_indicator' => $this->frameworkRoute(PlanIndicator::query()->with('indicator.result.proposal')->find($id)?->indicator),
            'result' => route('results.index'),
            'transfer' => route('transfers.index'),
            'account' => route('admin.accounts.index'),
            'user' => route('admin.users.index'),
            'role' => route('admin.users.index', ['tab' => 'roles']),
            'meal_coverage' => route('admin.cities.index'),
            'supervision' => route('admin.users.index', ['tab' => 'supervision']),
            default => null,
        };
    }

    public function frameworkRoute(?Indicator $indicator): ?string
    {
        $result = $indicator?->result;

        if ($result === null) {
            return null;
        }

        if ($result->proposal !== null) {
            return route('proposals.show', ['proposal' => $result->proposal, 'ptab' => 'logframe']);
        }

        return route('results.index', ['program' => $result->program_id ?? 'none']).'#framework-result-'.$result->id;
    }

    /**
     * Which of the given records still exist — one query per type.
     *
     * @param  array<string, list<int>>  $idsByType
     * @return array<string, list<int>>
     */
    public function existing(array $idsByType): array
    {
        $existing = [];

        foreach ($idsByType as $type => $ids) {
            $class = Relation::getMorphedModel($type);
            $existing[$type] = $class === null ? [] : array_values($class::query()
                ->whereKey(array_values(array_unique($ids)))
                ->pluck((new $class)->getKeyName())
                ->map(fn (int|string $id): int => (int) $id)
                ->sort()
                ->all());
        }

        return $existing;
    }

    /**
     * A donor report has its own page, open to its responsible person
     * without any money permission (DonorReportPolicy::view).
     */
    private function donorReportRoute(int $id): ?string
    {
        return DonorReport::query()->whereKey($id)->exists() ? route('donor-reports.show', $id) : null;
    }

    /**
     * A show route bound by slug needs the record itself, not its id — the
     * id a notification or activity row stores is no longer a valid route
     * parameter on its own.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function showRoute(string $routeName, string $modelClass, int $id): ?string
    {
        $record = array_key_exists($id, $this->preloaded[$modelClass] ?? []) ? $this->preloaded[$modelClass][$id] : $modelClass::query()->find($id);

        return $record === null ? null : route($routeName, $record);
    }

    /**
     * The page of the row that took a project over (Y-16, D-94), for a
     * notification or activity stored before the backfill re-pointed it.
     */
    private function successorRoute(int $projectId): ?string
    {
        $row = array_key_exists($projectId, $this->successors) ? $this->successors[$projectId] : app(ProjectSuccessor::class)->rowFor($projectId);

        return $row === null ? null : route('projects.show', $row);
    }
}
