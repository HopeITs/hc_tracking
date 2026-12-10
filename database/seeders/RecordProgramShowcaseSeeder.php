<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Cities\AssignMealCoverage;
use App\Actions\Proposals\SetGrantDates;
use App\Actions\Results\CopyResultTree;
use App\Actions\Results\SaveResult;
use App\Actions\Risks\SaveFrameworkRisk;
use App\Actions\Targets\AttachLibraryIndicatorToResult;
use App\Actions\Targets\SaveProposalTargetsGrid;
use App\Actions\Tasks\CreateTask;
use App\Enums\AssignmentStatus;
use App\Enums\IndicatorMeasure;
use App\Enums\MealCoverageScope;
use App\Enums\Period;
use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Events\ProposalStatusChanged;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\HrCenter;
use App\Models\HrCity;
use App\Models\HrEmployee;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ProposalStatusNote;
use App\Models\Result;
use App\Models\Risk;
use App\Models\Task;
use App\Models\User;
use App\Support\MealCoverage;
use Carbon\CarbonImmutable;
use Database\Seeders\Concerns\SeedsPlaceFacts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/**
 * Fills the program and city pages and the proposals' Centers sections
 * (location rows) so no panel is empty:
 *
 * 1. Every program gets a showcase results framework (impact, outcome, two
 *    outputs, each with a library indicator; SaveResult and
 *    AttachLibraryIndicatorToResult) and three framework risks, one of them
 *    high (SaveFrameworkRisk). A program with no delivery gets an approved
 *    proposal with a signed agreement and two location rows, in governorates
 *    that have no center yet.
 * 2. Every governorate gets a MEAL officer (AssignMealCoverage), and the new
 *    rows in governorates with HR centres sit at one.
 * 3. Every location row gets its beneficiary targets (entered on the
 *    proposal form in the app), three tasks (CreateTask) and targets on its
 *    proposal's framework indicators (SaveProposalTargetsGrid; the program
 *    framework is copied into the proposal first with CopyResultTree when
 *    it has none). A rejected proposal's rows take no targets, and a row its
 *    responsible turned down takes no beneficiary targets. A center's own
 *    files are no longer added (spec 2026-12-09, decision 8).
 * 4. The rows of donor-approved proposals get the facts a center's state is
 *    read from (spec 2026-12-09 §6.2): see lifecycle().
 *
 * Runs as a Super Admin. Assigning a MEAL officer belongs to the MEAL Manager
 * slot holder alone, so that one ability is granted for those calls only.
 * Reuses HR cities, centres and employees (never creates HR people), records
 * no activity and sends no notification.
 *
 * Not part of DatabaseSeeder. Run it by hand:
 *
 *     php artisan db:seed --class=RecordProgramShowcaseSeeder
 *
 * Safe to run again: every block looks up what it would write first.
 */
class RecordProgramShowcaseSeeder extends Seeder
{
    use SeedsPlaceFacts;

    private User $actor;

    private bool $grantMealCoverage = false;

    /** @var list<int> */
    private array $people = [];

    public function run(): void
    {
        $actor = User::query()->role('Super Admin')->orderBy('id')->first();

        if ($actor === null) {
            $this->command?->warn('No Super Admin user: nothing seeded.');

            return;
        }

        $this->actor = $actor;
        $this->people = $this->activePeople();
        $notifications = Notification::getFacadeRoot();
        $previousUser = Auth::user();
        $clock = Carbon::getTestNow();
        Notification::fake();
        Auth::setUser($this->actor);
        Gate::before(fn (User $user, string $ability): ?bool => $this->grantMealCoverage && $ability === 'manage' ? true : null);

        try {
            Activity::withoutRecording(function (): void {
                $programs = Program::query()->orderBy('id')->get();

                foreach ($programs as $index => $program) {
                    $this->framework($program, $index);
                    $this->risks($program);
                }

                $this->deliveryForIdlePrograms($programs);
                $this->mealOfficers();

                foreach (ProposalLocation::query()->with(['proposal', 'ownerAssignment'])->orderBy('id')->get() as $index => $row) {
                    $this->details($row, $index);
                    $this->tasks($row, $index);
                }

                foreach (Proposal::query()->whereHas('locations')->orderBy('id')->get() as $proposal) {
                    $this->targets($proposal);
                }

                $this->lifecycle();
            });
        } finally {
            $this->grantMealCoverage = false;
            Carbon::setTestNow($clock);
            Notification::swap($notifications);

            if ($previousUser === null) {
                Auth::forgetUser();
            } else {
                Auth::setUser($previousUser);
            }
        }
    }

    /**
     * Active HR employees who have an account, other than the administrators.
     *
     * @return list<int>
     */
    private function activePeople(): array
    {
        $ids = User::query()->whereNotNull('employee_id')
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', 'Super Admin'))
            ->orderBy('id')->pluck('employee_id')->map(fn (int|string $id): int => (int) $id)->all();
        $active = HrEmployee::query()->whereKey($ids)->where('is_active', true)->pluck('id')->map(fn (int|string $id): int => (int) $id)->all();

        return array_values(array_filter($ids, fn (int $id): bool => in_array($id, $active, true)));
    }

    private function person(int $index): ?int
    {
        return $this->people === [] ? null : $this->people[$index % count($this->people)];
    }

    /**
     * Impact, outcome and two outputs under the program, each measured by a
     * library indicator of its level. Skipped once the impact exists.
     */
    private function framework(Program $program, int $index): void
    {
        $name = $program->name;
        $impactStatement = "People reached by {$name} lead safer and more self-reliant lives.";

        if (Result::query()->programFramework()->where('program_id', $program->id)->where('statement', $impactStatement)->exists()) {
            return;
        }

        $save = app(SaveResult::class);
        $node = fn (string $statement, ResultType $type, ?Result $parent): Result => $save->handle(null, [
            'statement' => $statement,
            'type' => $type->value,
            'checkout_period' => ($type === ResultType::Output ? Period::Quarterly : Period::Annual)->value,
            'program_id' => $program->id,
            'parent_id' => $parent?->id,
        ]);

        $impact = $node($impactStatement, ResultType::Impact, null);
        $outcome = $node("Participants of {$name} apply what they learned in their daily lives.", ResultType::Outcome, $impact);
        $outputs = [
            $node("{$name} sessions delivered to the planned groups.", ResultType::Output, $outcome),
            $node("{$name} participants followed up after each cycle.", ResultType::Output, $outcome),
        ];

        $this->measure($impact, 'impact', $index);
        $this->measure($outcome, 'outcome', $index);

        foreach ($outputs as $offset => $output) {
            $this->measure($output, 'output', $index * 2 + $offset);
        }
    }

    private function measure(Result $result, string $level, int $offset): void
    {
        $entries = LibraryIndicator::query()->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('program_id')->orWhere('program_id', $result->program_id))
            ->where('suggested_level', $level)->orderBy('id')->pluck('id');

        if ($entries->isEmpty()) {
            $entries = LibraryIndicator::query()->where('is_active', true)->whereNull('suggested_level')
                ->where(fn ($query) => $query->whereNull('program_id')->orWhere('program_id', $result->program_id))->orderBy('id')->pluck('id');
        }

        if ($entries->isNotEmpty()) {
            app(AttachLibraryIndicatorToResult::class)->forResult($result, (int) $entries[$offset % $entries->count()]);
        }
    }

    /**
     * Three framework risks per program: one high, one medium, one low.
     */
    private function risks(Program $program): void
    {
        if (Risk::query()->where('program_id', $program->id)->exists()) {
            return;
        }

        $risks = [
            ['name' => 'انقطاع التمويل قبل نهاية الدورة', 'name_en' => 'Funding stops before the cycle ends', 'likelihood' => 3, 'severity' => 3, 'solution' => 'Keep a reserve for three months of running costs and talk to a second donor early.'],
            ['name' => 'تسرب المشاركين بسبب تكاليف النقل', 'name_en' => 'Participants drop out over transport costs', 'likelihood' => 2, 'severity' => 2, 'solution' => 'Cover transport for families far from the centre and hold sessions closer to them.'],
            ['name' => 'انقطاع الكهرباء يقصر الجلسات', 'name_en' => 'Power cuts shorten the sessions', 'likelihood' => 2, 'severity' => 1, 'solution' => 'Schedule morning sessions and keep the generator fuelled.'],
        ];

        foreach ($risks as $risk) {
            app(SaveFrameworkRisk::class)->handle($program, null, $risk);
        }
    }

    /**
     * An approved, funded proposal with two location rows for every program
     * that has none, in governorates without a center yet.
     *
     * @param  iterable<int, Program>  $programs
     */
    private function deliveryForIdlePrograms(iterable $programs): void
    {
        $donor = Donor::query()->where('is_internal', false)->orderBy('id')->first() ?? Donor::query()->orderBy('id')->first();
        $busy = ProposalLocation::query()->distinct()->pluck('city_id')->map(fn (int|string $id): int => (int) $id)->all();
        $cities = HrCity::query()->orderByDesc('is_active')->orderBy('id')->pluck('id')->map(fn (int|string $id): int => (int) $id)->all();
        $free = array_values(array_diff($cities, $busy));
        $pick = 0;

        foreach ($programs as $index => $program) {
            $number = 'HC-2026-'.(950 + $program->id);

            if (ProposalLocation::query()->where('program_id', $program->id)->exists() || $donor === null || $cities === []) {
                continue;
            }

            $proposal = Proposal::query()->where('internal_project_number', $number)->first() ?? tap(new Proposal([
                'name' => $program->name.' Community Programme',
                'donor_id' => $donor->id,
                'internal_project_number' => $number,
                'planned_date_begin' => '2026-01-01',
                'planned_date_end' => '2026-12-31',
                'actual_date_begin' => '2026-01-01',
                'narrative' => "A year of {$program->name} activities in two governorates, run from the local centres with families and partners.",
            ]), function (Proposal $proposal): void {
                $proposal->forceFill(['status' => ProposalStatus::Approved])->save();
            });

            DonorProposal::query()->firstOrCreate(['proposal_id' => $proposal->id], [
                'donor_id' => $donor->id,
                'budget' => 60000 + 15000 * $index,
                'currency' => 'USD',
                'external_project_number' => 'SHOW-'.$program->id,
            ]);

            foreach ([0, 1] as $sort) {
                $cityId = $free[$pick] ?? $cities[$pick % count($cities)];
                $pick++;
                $row = new ProposalLocation;
                $row->forceFill([
                    'proposal_id' => $proposal->id,
                    'city_id' => $cityId,
                    'program_id' => $program->id,
                    'responsible_employee_id' => $this->person($index * 2 + $sort),
                    'is_new' => false,
                    'sort' => $sort + 1,
                ])->save();

                $center = HrCenter::query()->where('city_id', $cityId)->where('is_active', true)->orderBy('id')->value('id');

                if ($center !== null) {
                    $row->centers()->create(['center_id' => (int) $center]);
                }
            }
        }
    }

    /**
     * A MEAL officer for every governorate that has none, picked among the
     * people who may be one (MealCoverage::eligibleOfficerEmployeeIds: an
     * active approver account); none when nobody qualifies.
     */
    private function mealOfficers(): void
    {
        $covered = MealCoverageAssignment::query()->where('scope_type', MealCoverageScope::City->value)->pluck('city_id')->map(fn (int|string $id): int => (int) $id)->all();
        $candidates = MealCoverage::eligibleOfficerEmployeeIds();

        foreach (HrCity::query()->orderBy('id')->pluck('id') as $index => $cityId) {
            $officer = $candidates === [] ? null : $candidates[$index % count($candidates)];

            if (in_array((int) $cityId, $covered, true) || $officer === null) {
                continue;
            }

            $this->grantMealCoverage = true;

            try {
                app(AssignMealCoverage::class)->handle(MealCoverageScope::City, (int) $cityId, $officer);
            } finally {
                $this->grantMealCoverage = false;
            }
        }
    }

    /**
     * The row's beneficiary targets, which the proposal form enters in the
     * app (a center has no description of its own any more). Left alone once
     * set, and on a row its responsible turned down.
     */
    private function details(ProposalLocation $row, int $index): void
    {
        if ($row->target_beneficiaries !== null || $row->isOwnerRejected()) {
            return;
        }

        $men = 40 + ($index * 7) % 60;
        $women = 50 + ($index * 11) % 70;
        $boys = 30 + ($index * 5) % 40;
        $girls = 35 + ($index * 3) % 45;

        $row->forceFill([
            'target_men' => $men,
            'target_women' => $women,
            'target_boys' => $boys,
            'target_girls' => $girls,
            'target_beneficiaries' => $men + $women + $boys + $girls,
        ])->saveQuietly();
    }

    /**
     * Three tasks on the row: one done, one under way, one late.
     */
    private function tasks(ProposalLocation $row, int $index): void
    {
        if (Task::query()->withoutGlobalScopes()->where('source_type', 'proposal_location')->where('source_id', $row->id)->exists()) {
            return;
        }

        $today = CarbonImmutable::today();
        $assignee = $row->responsible_employee_id ?? $this->person($index);
        $tasks = [
            ['Register the first group of participants', TaskStatus::Done, TaskPriority::High, $today->subDays(30)],
            ['Prepare the monthly attendance sheets', TaskStatus::InProgress, TaskPriority::Medium, $today->addDays(6 + $index % 5)],
            ['Book the hall for the parents\' open day', TaskStatus::Todo, TaskPriority::Low, $today->subDays(2 + $index % 4)],
        ];

        foreach ($tasks as [$title, $status, $priority, $due]) {
            app(CreateTask::class)->handle('proposal_location', $row->id, [
                'newTaskTitle' => $title,
                'newTaskDescription' => 'Raised so the centre\'s team can follow it on the proposal page.',
                'newTaskStatus' => $status->value,
                'newTaskPriority' => $priority->value,
                'newTaskDueDate' => $due->toDateString(),
                'newTaskAssignedTo' => $assignee === null ? [] : [$assignee],
            ], $this->actor->id);
        }
    }

    /**
     * Move the rows of donor-approved proposals into delivery: the grant
     * dates are filled in (SetGrantDates), the responsible accepts the row,
     * signed in as themselves, and MEAL's template confirmation is recorded
     * on it; the proposal then moves from approved to active, as confirming
     * a report template does. Every seventh proposal stays waiting for its
     * responsible, the one before it waits for MEAL's template, and the rows
     * of the first two confirmed grants that have already ended are stopped
     * on the grant's last day. Rows a responsible turned down and rows of
     * rejected proposals are left alone.
     */
    private function lifecycle(): void
    {
        $today = CarbonImmutable::today();
        $proposals = Proposal::query()->whereHas('locations')
            ->whereIn('status', array_map(fn (ProposalStatus $status): string => $status->value, ProposalStatus::approvedByDonor()))
            ->where('status', '!=', ProposalStatus::FinalReports->value)
            ->where('kind', '!=', 'payroll')
            ->orderBy('id')->get();
        $stoppedGrants = 0;

        foreach ($proposals as $index => $proposal) {
            $stage = match ($index % 7) {
                6 => 'waiting_for_responsible',
                5 => 'waiting_for_template',
                default => 'running',
            };

            if ($stage === 'waiting_for_responsible') {
                continue;
            }

            if ($proposal->lacksGrantDates() && $proposal->planned_date_begin !== null && $proposal->planned_date_end !== null) {
                app(SetGrantDates::class)->handle($proposal, [
                    'begin' => $proposal->planned_date_begin->toDateString(),
                    'end' => $proposal->planned_date_end->toDateString(),
                ], $this->actor);
                $proposal->refresh();
            }

            $end = $proposal->effectiveDateEnd();
            $stop = $stage === 'running' && $end !== null && $end->lt($today) && $stoppedGrants < 2;
            $stoppedGrants += $stop ? 1 : 0;
            $confirmed = [];

            foreach ($proposal->locations()->with('ownerAssignment')->orderBy('id')->get() as $row) {
                if ($row->isOwnerRejected()) {
                    continue;
                }

                if ($row->isWaitingForResponsible()) {
                    $this->acknowledge($row);
                    $row->unsetRelation('ownerAssignment');
                }

                if ($stage === 'running' && ! $row->isWaitingForResponsible()) {
                    $row->markTemplateConfirmed();
                    $confirmed[] = $row;
                }
            }

            if ($stage === 'running') {
                $this->activate($proposal->refresh());
            }

            foreach ($stop ? $confirmed : [] as $row) {
                if (! $row->hasStopped()) {
                    $this->stopPlace($row, $end, 'The grant ended and the center closed.');
                }
            }
        }
    }

    /**
     * An approved proposal moves to active once none of its open rows waits
     * for MEAL's template, with the status note confirming a template writes.
     */
    private function activate(Proposal $proposal): void
    {
        if ($proposal->status !== ProposalStatus::Approved || $proposal->locations()->open()->waitingForTemplate()->exists()) {
            return;
        }

        $proposal->forceFill(['status' => ProposalStatus::Active])->save();

        ProposalStatusNote::query()->create([
            'proposal_id' => $proposal->id,
            'status' => ProposalStatus::Active,
            'context' => __('proposals.activated_with_report_template'),
            'date' => today()->toDateString(),
            'changed_by' => $this->actor->id,
            'is_correction' => false,
        ]);

        ProposalStatusChanged::dispatch($proposal->id, ProposalStatus::Approved, ProposalStatus::Active, $this->actor->id);
    }

    /**
     * The responsible accepts the row, signed in as themselves; a row with no
     * open appointment gets one first, as saving the row would have made.
     * Nothing happens when the responsible has no account.
     */
    private function acknowledge(ProposalLocation $row): void
    {
        $responsible = $row->responsible_employee_id === null ? null : User::query()->where('employee_id', $row->responsible_employee_id)->first();

        if ($responsible === null) {
            return;
        }

        $assignment = $row->currentAssignment('responsible_employee_id') ?? $row->assignments()->create([
            'field' => 'responsible_employee_id',
            'employee_id' => (int) $row->responsible_employee_id,
            'assigned_by' => $this->actor->id,
            'status' => AssignmentStatus::Pending,
        ]);

        Auth::setUser($responsible);

        try {
            if ($assignment->status === AssignmentStatus::Pending) {
                $assignment->acknowledge($responsible);
            }
        } finally {
            Auth::setUser($this->actor);
        }
    }

    /**
     * One target per library-linked framework indicator on each of the
     * proposal's rows that has none, copying the program framework in first
     * when the proposal has no indicator for the row's program.
     */
    private function targets(Proposal $proposal): void
    {
        if ($proposal->status->isTerminal() || $proposal->isPayroll()) {
            return;
        }

        $rows = $proposal->locations()->whereNotNull('program_id')->whereDoesntHave('targets')->orderBy('id')->get();
        $cells = [];

        foreach ($rows as $row) {
            $indicators = $this->indicatorsFor($proposal, (int) $row->program_id);

            if ($indicators->isEmpty()) {
                $root = Result::query()->programFramework()->where('program_id', $row->program_id)
                    ->whereNull('parent_id')->where('type', ResultType::Impact->value)->orderBy('id')->first();

                if ($root !== null && ! $proposal->results()->where('copied_from_id', $root->id)->exists()) {
                    app(CopyResultTree::class)->handle($root, $proposal);
                }

                $indicators = $this->indicatorsFor($proposal, (int) $row->program_id);
            }

            foreach ($indicators->take(4)->values() as $position => $indicator) {
                $cells[] = [
                    'indicator_id' => $indicator->id,
                    'location_id' => $row->id,
                    'value' => (string) ($indicator->measure === IndicatorMeasure::Percentage ? 70 + 5 * ($position % 4) : 40 * ($position + 1) + $row->id % 25),
                    'period' => Period::Annual->value,
                    'version' => null,
                ];
            }
        }

        if ($cells !== []) {
            app(SaveProposalTargetsGrid::class)->handle($proposal, $cells);
        }
    }

    /**
     * @return Collection<int, Indicator>
     */
    private function indicatorsFor(Proposal $proposal, int $programId): Collection
    {
        return Indicator::query()
            ->whereIn('result_id', Result::query()->proposalFramework($proposal->id)
                ->where(fn ($query) => $query->whereNull('program_id')->orWhere('program_id', $programId))->select('id'))
            ->whereNotNull('library_indicator_id')
            ->orderBy('id')
            ->get()
            ->toBase();
    }
}
