<?php

namespace Database\Seeders;

use App\Actions\Locations\SyncLocationSectors;
use App\Actions\Proposals\ApproveProposalChange;
use App\Actions\Proposals\RejectProposalChange;
use App\Actions\Proposals\RequestProposalChange;
use App\Actions\Proposals\ReviewProposalChange;
use App\Actions\Proposals\SaveDefaultReviewerSlots;
use App\Actions\Proposals\WithdrawProposalChange;
use App\Actions\Results\SaveAssumption;
use App\Actions\RiskLibrary\DeactivateRiskLibraryEntry;
use App\Actions\RiskLibrary\SaveRiskLibraryEntry;
use App\Actions\StrategicPlans\ReviewStrategicPlan;
use App\Actions\StrategicPlans\SaveStrategicPlan;
use App\Actions\StrategicPlans\SubmitStrategicPlan;
use App\Enums\AssignmentStatus;
use App\Enums\IndicatorMeasure;
use App\Models\Activity;
use App\Models\Assignment;
use App\Models\Assumption;
use App\Models\Donor;
use App\Models\HrCenter;
use App\Models\HrPosition;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalAttentionDismissal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\RiskLibrary;
use App\Models\Sector;
use App\Models\StrategicPlan;
use App\Models\Strategy;
use App\Models\User;
use App\Models\UserTodo;
use App\Support\Slots;
use App\Support\StrategicPlanIndicators;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fills the proposal and strategy panels the demo data leaves empty: the
 * default reviewer slots (notification_settings), change requests in every
 * state with their slot reviews, location centers and sectors, partner
 * donors, owner assignments, logframe assumptions, the hidden-attention
 * list, strategic plans (draft, sent back, waiting, approved) with their
 * years and targets, the risk library and the administrators' to-do lists.
 *
 * It goes through the real actions as users holding the right roles (a
 * Super Admin, and the HR holders of the Finance and MEAL Manager slots),
 * reuses existing HR-synced users, proposals and programs, never creates HR
 * people, and records no activity and sends no notification. Not part of
 * DatabaseSeeder. Run it by hand; it is safe to run again: every block looks
 * up what it would write first.
 *
 * Run: php artisan db:seed --class=ProposalStrategyShowcaseSeeder
 */
class ProposalStrategyShowcaseSeeder extends Seeder
{
    /**
     * The HR position title behind each default reviewer slot.
     *
     * @var array<string, string>
     */
    private const SlotPositions = [
        'meal_manager' => 'MEAL Manager',
        'finance_manager' => 'Senior Financial Manager',
        'fundraising_manager' => 'Projects and Fundraising Manager',
        'ceo' => 'Chief Executive Officer',
    ];

    private User $actor;

    private CarbonImmutable $today;

    public function run(): void
    {
        $admins = User::query()->role(config('access-control.administrator_roles', []))->whereNotNull('employee_id')->orderBy('id')->get();

        if ($admins->isEmpty()) {
            $this->command?->warn('No HR-synced administrator found: run hr:sync-users first.');

            return;
        }

        $this->actor = $admins->first();
        $this->today = CarbonImmutable::today();

        // The actions notify people directly; a showcase must stay quiet.
        Notification::fake();

        Activity::withoutRecording(function () use ($admins): void {
            $this->actAs($this->actor);

            $this->seedReviewerSlots();
            $this->seedRiskLibrary();
            $this->seedLocationCenters();
            $this->seedLocationSectors();
            $this->seedPartners();
            $this->seedAssignments();
            $this->seedAssumptions();
            $this->seedChangeRequests();
            $this->seedStrategicPlans();
            $this->seedTodos($admins);
            $this->seedAttentionDismissals($admins);
        });

        Auth::forgetUser();
    }

    /**
     * The HR positions behind the MEAL, Finance, Fundraising and CEO slots,
     * so change request reviews have holders. Left alone once set.
     */
    private function seedReviewerSlots(): void
    {
        if (DB::table('notification_settings')->where('key', 'proposal_default_reviewers')->exists()) {
            return;
        }

        $positions = [];

        foreach (self::SlotPositions as $slot => $title) {
            $positions[$slot] = HrPosition::query()->where('title_en', $title)->orderBy('id')->value('id');
            $positions[$slot] = $positions[$slot] === null ? null : (int) $positions[$slot];
        }

        app(SaveDefaultReviewerSlots::class)->handle($positions, $this->actor);
    }

    /**
     * Fifteen common NGO risks in both languages; two are switched off.
     */
    private function seedRiskLibrary(): void
    {
        $entries = [
            ['Local currency loses value and erodes the budget', 'انخفاض قيمة العملة المحلية وتآكل الميزانية', 'Financial', 3, 3],
            ['Bank transfers into the country are delayed or blocked', 'تأخر أو تعثر التحويلات المصرفية إلى البلد', 'Financial', 2, 3],
            ['Prices of supplies rise between budget and purchase', 'ارتفاع أسعار المستلزمات بين إعداد الميزانية والشراء', 'Financial', 3, 2],
            ['Security incidents stop field activities', 'توقف الأنشطة الميدانية بسبب حوادث أمنية', 'Security', 2, 3],
            ['Road closures prevent access to the site', 'إغلاق الطرق يمنع الوصول إلى موقع العمل', 'Security', 2, 2],
            ['Key staff leave before the project ends', 'مغادرة كوادر أساسية قبل انتهاء المشروع', 'Operational', 2, 2],
            ['Power and fuel shortages interrupt sessions', 'انقطاع الكهرباء ونقص الوقود يعطلان الجلسات', 'Operational', 3, 2],
            ['Suppliers deliver late or below specification', 'تأخر الموردين أو تسليم مواد دون المواصفات', 'Operational', 2, 2],
            ['Beneficiaries drop out before completing the activity', 'انسحاب المستفيدين قبل إكمال النشاط', 'Programmatic', 2, 2],
            ['Targeting misses the most vulnerable households', 'عدم وصول الاستهداف إلى الأسر الأكثر ضعفاً', 'Programmatic', 1, 3],
            ['New permits or approvals are required by authorities', 'اشتراط السلطات تصاريح أو موافقات جديدة', 'Compliance', 2, 2],
            ['Donor reporting requirements are missed', 'عدم الالتزام بمتطلبات التقارير للمانح', 'Compliance', 1, 3],
            ['Community tension over who is selected', 'توتر مجتمعي حول آلية اختيار المستفيدين', 'Reputational', 1, 2],
            ['Earthquake or flood damages the facilities', 'تضرر المرافق بسبب زلزال أو فيضان', 'Environmental', 1, 3],
            ['Disease outbreak forces sessions to close', 'تفشي مرض يفرض إغلاق الجلسات', 'Health', 1, 3],
        ];

        // Only the MEAL Manager slot holder with risk-library.manage may write the
        // library; when nobody qualifies the rows are written the way the action does.
        $mealUser = $this->slotHolder('meal_manager');
        $mayUseActions = $mealUser !== null && Gate::forUser($mealUser)->allows('create', RiskLibrary::class);

        if ($mayUseActions) {
            $this->actAs($mealUser);
        }

        foreach ($entries as [$english, $arabic, $category, $likelihood, $severity]) {
            if (RiskLibrary::query()->where('title_en', $english)->exists()) {
                continue;
            }

            $input = [
                'title_en' => $english,
                'title_ar' => $arabic,
                'category' => $category,
                'default_likelihood' => $likelihood,
                'default_severity' => $severity,
            ];

            if ($mayUseActions) {
                app(SaveRiskLibraryEntry::class)->handle(null, $input);
            } else {
                RiskLibrary::query()->forceCreate([...$input, 'sort_order' => (int) RiskLibrary::query()->max('sort_order') + 1]);
            }
        }

        foreach (['Earthquake or flood damages the facilities', 'Disease outbreak forces sessions to close'] as $switchedOff) {
            $entry = RiskLibrary::query()->where('title_en', $switchedOff)->where('is_active', true)->first();

            if ($entry === null) {
                continue;
            }

            if ($mayUseActions) {
                app(DeactivateRiskLibraryEntry::class)->handle($entry->id);
            } else {
                $entry->forceFill(['is_active' => false])->save();
            }
        }

        $this->actAs($this->actor);
    }

    /**
     * The HR centers of a few location rows whose place has no report
     * template yet, so their place does not move under an existing one.
     * Rows are named by `rowKey()`.
     */
    private function seedLocationCenters(): void
    {
        $centersByRow = [
            'hc-2026-002-damascus-micro-project' => ['Hope Center/Micro - Damascus'],
            'hc-2026-002-latakia-micro-project' => ['Hope Center/Micro - Latakia'],
            'hc-2026-011-damascus-study-zone' => ['Study Zone Bab-Sharqi', 'Study Zone Bab-Touma'],
            'hc-2026-011-homs-study-zone' => ['Study Zone Al-Nouzha', 'Study Zone Armenian'],
            'hc-2026-011-latakia-study-zone' => ['Study Zone Ziraa 1', 'Study Zone Ziraa 2'],
            'hc-2026-011-tartus-study-zone' => ['Study Zone Tartous'],
            'hc-2026-005-aleppo-leadership-empowerment-achievement-program' => ['LEAP Aleppo'],
            'hc-2026-007-aleppo-development-impact-and-support-center' => ['ADISC'],
            'hc-2026-020-homs-micro-project' => ['Hope Center/Micro - Homs'],
        ];

        $rows = $this->rowsByKey(ProposalLocation::query()->where('city_wide', false)->whereDoesntHave('centers')->orderBy('id')->get());

        foreach ($centersByRow as $key => $names) {
            $row = $rows->get($key);

            if ($row === null) {
                continue;
            }

            $centerIds = HrCenter::query()->where('city_id', $row->city_id)->where('is_active', true)->whereIn('name_en', $names)->orderBy('id')->pluck('id');

            foreach ($centerIds as $centerId) {
                $row->centers()->create(['center_id' => (int) $centerId]);
            }
        }
    }

    /**
     * One or two sectors on every location row that has none, by program.
     */
    private function seedLocationSectors(): void
    {
        $sectorsByProgram = [
            1 => ['Protection', 'Education'],
            2 => ['Food security & livelihoods'],
            3 => ['Food security & livelihoods', 'Shelter & NFIs'],
            4 => ['Food security & livelihoods', 'Protection'],
            6 => ['Education', 'WASH'],
            7 => ['Education', 'Food security & livelihoods'],
            8 => ['Education'],
            10 => ['Education'],
            13 => ['Education', 'Protection'],
        ];
        $sectorIds = Sector::query()->where('is_active', true)->pluck('id', 'name_en');

        if ($sectorIds->isEmpty()) {
            return;
        }

        foreach (ProposalLocation::query()->with('ownerAssignment')->whereDoesntHave('sectors')->orderBy('id')->get() as $row) {
            if ($row->isOwnerRejected()) {
                continue;
            }

            $names = $sectorsByProgram[(int) $row->program_id] ?? ['Protection'];
            $chosen = array_values(array_filter(array_map(fn (string $name): ?int => isset($sectorIds[$name]) ? (int) $sectorIds[$name] : null, $names)));

            if ($chosen !== []) {
                app(SyncLocationSectors::class)->handle($row, $chosen);
            }
        }
    }

    /**
     * One or two partner organisations on the first donor-approved proposals.
     */
    private function seedPartners(): void
    {
        $donorIds = Donor::query()->orderBy('id')->limit(20)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if (count($donorIds) < 3) {
            return;
        }

        $proposals = Proposal::query()->orderBy('id')->limit(14)->get()->filter(fn (Proposal $proposal): bool => ! $proposal->partners()->exists())->values();

        foreach ($proposals as $i => $proposal) {
            $candidates = array_values(array_filter($donorIds, fn (int $id): bool => $id !== (int) $proposal->donor_id));
            $count = $i % 3 === 0 ? 2 : 1;
            $picked = [];

            for ($k = 0; $k < $count; $k++) {
                $picked[] = $candidates[($proposal->id * 3 + $k * 7) % count($candidates)];
            }

            $proposal->partners()->syncWithoutDetaching(array_values(array_unique($picked)));
        }
    }

    /**
     * The owner assignment of every location row with a responsible person
     * and none yet: most wait for an answer, a few (named by `rowKey()`)
     * were turned down with a reason.
     */
    private function seedAssignments(): void
    {
        $rejected = [
            'hc-2026-011-tartus-study-zone' => 'I am already running two Study Zones this term; please assign the Tartus coordinator.',
            'hc-2026-008-damascus-development-impact-and-support-center' => 'This grant was rejected by the donor, so I cannot take the location on.',
            'hc-2026-027-aleppo-relief-programs' => 'Relief distributions in Aleppo are covered by another team this year.',
        ];

        $rows = ProposalLocation::query()->whereNotNull('responsible_employee_id')->whereDoesntHave('assignments')->orderBy('id')->get()
            ->load(['proposal:id,internal_project_number', 'city', 'program']);

        foreach ($rows as $i => $row) {
            $reason = $rejected[$this->rowKey($row)] ?? null;
            $createdAt = $this->today->subDays(3 + $i % 9)->setTime(9, 30);

            $assignment = $row->assignments()->create([
                'field' => 'responsible_employee_id',
                'employee_id' => (int) $row->responsible_employee_id,
                'assigned_by' => $this->actor->id,
                'status' => $reason === null ? AssignmentStatus::Pending : AssignmentStatus::Rejected,
                'seen_at' => $i % 2 === 0 || $reason !== null ? $createdAt->addDay() : null,
                'responded_at' => $reason === null ? null : $createdAt->addDays(2),
                'responded_by' => $reason === null ? null : User::query()->where('employee_id', $row->responsible_employee_id)->value('id'),
                'response_note' => $reason,
            ]);

            Assignment::query()->whereKey($assignment->id)->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);
        }
    }

    /**
     * The rows by their readable key, the first row when two share one.
     *
     * @param  EloquentCollection<int, ProposalLocation>  $rows
     * @return Collection<string, ProposalLocation>
     */
    private function rowsByKey(EloquentCollection $rows): Collection
    {
        return $rows->load(['proposal:id,internal_project_number', 'city', 'program'])
            ->unique(fn (ProposalLocation $row): string => $this->rowKey($row))
            ->keyBy(fn (ProposalLocation $row): string => $this->rowKey($row));
    }

    /**
     * A row's readable key: its proposal's internal number, its city and its
     * program, slugged ("hc-2026-011-tartus-study-zone").
     */
    private function rowKey(ProposalLocation $row): string
    {
        return Str::slug(implode(' ', array_filter([
            $row->proposal?->internal_project_number,
            $row->city?->name_en,
            $row->program?->name_en,
        ])));
    }

    /**
     * The assumptions of each proposal that has a logical framework.
     */
    private function seedAssumptions(): void
    {
        $statements = [
            ['outcome', 'Graduates find employers willing to take on trainees from the center.', 'holds'],
            ['outcome', 'The local market keeps demand for the trades being taught.', 'at_risk'],
            ['output', 'Trainers stay with the center for the whole cohort.', 'holds'],
            ['output', 'Fuel and power are available for the workshop most days.', 'at_risk'],
            ['activity', 'Families allow young women to attend the evening classes.', 'holds'],
            ['activity', 'Toolkit suppliers keep the agreed prices for the year.', 'broken'],
        ];

        $proposalIds = Result::query()->whereNotNull('proposal_id')->distinct()->pluck('proposal_id');

        foreach (Proposal::query()->whereKey($proposalIds)->get() as $proposal) {
            foreach ($statements as [$type, $statement, $status]) {
                if (Assumption::query()->where('proposal_id', $proposal->id)->where('statement', $statement)->exists()) {
                    continue;
                }

                $resultId = Result::query()->where('proposal_id', $proposal->id)->where('type', $type)->orderBy('id')->value('id');

                if ($resultId === null) {
                    continue;
                }

                app(SaveAssumption::class)->handle($proposal, null, [
                    'statement' => $statement,
                    'status' => $status,
                    'result_id' => (int) $resultId,
                ]);
            }
        }
    }

    /**
     * Change requests in every state: waiting for both reviews, half
     * reviewed, ready to decide, approved, rejected and withdrawn. Each
     * goes on its own donor-approved proposal (one pending at a time).
     */
    private function seedChangeRequests(): void
    {
        $financeUser = $this->slotHolder('finance_manager');
        $mealUser = $this->slotHolder('meal_manager');

        $scenarios = [
            ['end' => 3, 'reviews' => [], 'outcome' => null,
                'reason' => 'The donor agreed a three-month no-cost extension after the summer access restrictions.'],
            ['notes' => 'Partner coordination meetings move from monthly to every two weeks.', 'reviews' => ['finance_manager' => ['no_objection', null]], 'outcome' => null,
                'reason' => 'Coordination with the local partner needs a closer rhythm during the second cohort.'],
            ['end' => 6, 'reviews' => ['finance_manager' => ['no_objection', null], 'meal_manager' => ['remarks', 'The final evaluation must move with the new end date.']], 'outcome' => null,
                'reason' => 'Delayed procurement means the activities need six more months to finish properly.'],
            ['notes' => 'Monitoring visits are now joint visits with the donor focal point.', 'reviews' => ['finance_manager' => ['no_objection', null], 'meal_manager' => ['no_objection', null]], 'outcome' => 'approve',
                'reason' => 'The donor asked to join our monitoring visits from this quarter on.'],
            ['end' => 12, 'reviews' => ['finance_manager' => ['remarks', 'A full year more is not covered by the remaining balance.']], 'outcome' => 'reject',
                'reason' => 'The team would like a twelve-month extension to reach the full beneficiary target.', 'note' => 'A twelve-month extension is not covered by the agreement; ask the donor first.'],
            ['notes' => 'Distribution days move to Thursdays.', 'reviews' => [], 'outcome' => 'withdraw',
                'reason' => 'Distribution days should move to Thursdays to match the market day.'],
        ];

        $candidates = Proposal::query()
            ->whereDoesntHave('changeRequests')
            ->orderBy('id')
            ->get()
            ->filter(fn (Proposal $proposal): bool => $proposal->status->isApprovedByDonor())
            ->values();

        foreach ($scenarios as $scenario) {
            if (ProposalChangeRequest::query()->where('reason', $scenario['reason'])->exists()) {
                continue;
            }

            while (($proposal = $candidates->shift()) !== null) {
                $request = $this->requestChange($proposal, $scenario);

                if ($request !== null) {
                    break;
                }
            }

            if ($proposal === null || $request === null) {
                $this->command?->warn('No donor-approved proposal left for a change request.');

                return;
            }

            foreach ($scenario['reviews'] as $slot => [$verdict, $note]) {
                $reviewer = $slot === 'finance_manager' ? $financeUser : $mealUser;

                if ($reviewer !== null) {
                    $this->actAs($reviewer);
                    app(ReviewProposalChange::class)->handle($request, $slot, $verdict, $note);
                }
            }

            $this->actAs($this->actor);

            match ($scenario['outcome']) {
                'approve' => app(ApproveProposalChange::class)->handle($request),
                'reject' => app(RejectProposalChange::class)->handle($request, $scenario['note']),
                'withdraw' => app(WithdrawProposalChange::class)->handle($request),
                default => null,
            };
        }
    }

    /**
     * @param  array{reason: string, end?: int, notes?: string}  $scenario
     */
    private function requestChange(Proposal $proposal, array $scenario): ?ProposalChangeRequest
    {
        $data = isset($scenario['end']) && $proposal->planned_date_end !== null
            ? ['plannedDateEnd' => $proposal->planned_date_end->addMonths($scenario['end'])->toDateString()]
            : ['notes' => trim(($proposal->notes ?? '')."\n\n".($scenario['notes'] ?? $scenario['reason']))];

        try {
            return app(RequestProposalChange::class)->handle($proposal, $data, $scenario['reason']);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Strategic plans of the current strategy's programs in every state:
     * approved, waiting for the program manager, sent back and draft.
     */
    private function seedStrategicPlans(): void
    {
        $year = $this->today->year;
        $strategy = Strategy::query()->where('start_year', '<=', $year)->where('end_year', '>=', $year)->orderBy('id')->first()
            ?? Strategy::query()->orderByDesc('end_year')->first();

        if ($strategy === null) {
            return;
        }

        $states = ['approved', 'approved', 'submitted', 'submitted', 'returned', 'returned', 'draft', 'draft'];
        $programs = Program::query()->where('strategy_id', $strategy->id)->orderBy('id')->get()
            ->filter(fn (Program $program): bool => StrategicPlanIndicators::for($program->id)->isNotEmpty())
            ->values()
            ->take(count($states));

        foreach ($programs as $i => $program) {
            if (StrategicPlan::query()->where('strategy_id', $strategy->id)->where('program_id', $program->id)->exists()) {
                continue;
            }

            $state = $states[$i];
            $years = range($strategy->start_year, $strategy->end_year);
            $indicators = StrategicPlanIndicators::for($program->id)->take(3);
            $goals = [];
            $targets = [];

            foreach ($years as $k => $planYear) {
                $goals[$planYear] = $this->goalFor((string) $program->name, $k, count($years));

                foreach ($indicators as $n => $indicator) {
                    $targets[$indicator->id][$planYear] = $indicator->measure === IndicatorMeasure::Percentage
                        ? (string) min(100, 55 + $k * 8)
                        : (string) ((120 + $n * 80) * ($k + 1));
                }
            }

            // A draft still being written: the last year has no goal and one figure is open.
            if ($state === 'draft') {
                $goals[end($years)] = null;
                $targets[$indicators->first()->id][end($years)] = null;
            }

            $plan = app(SaveStrategicPlan::class)->handle($this->actor, $strategy, $program, [
                'goals' => $goals,
                'indicators' => array_values($indicators->pluck('id')->all()),
                'targets' => $targets,
            ]);

            if ($state === 'draft') {
                continue;
            }

            $plan = app(SubmitStrategicPlan::class)->handle($this->actor, $plan);

            if ($state === 'approved') {
                app(ReviewStrategicPlan::class)->approve($this->actor, $plan);
            } elseif ($state === 'returned') {
                app(ReviewStrategicPlan::class)->sendBack($this->actor, $plan, 'The later years repeat the first year\'s goal; say what changes as the program grows, and check the figures for 2029 and 2030.');
            }
        }
    }

    private function goalFor(string $program, int $index, int $count): string
    {
        return match (true) {
            $index === 0 => "Set up {$program} in every planned city and reach the first full cohort.",
            $index === $count - 1 => "Hand {$program} over to local partners with the results documented.",
            $index < $count / 2 => "Grow {$program} by a third and keep at least 80% of participants to the end.",
            default => "Hold {$program} at full size and raise the share of graduates who find work.",
        };
    }

    /**
     * Each administrator's own to-do list: open lines and ticked ones.
     *
     * @param  Collection<int, User>  $admins
     */
    private function seedTodos(Collection $admins): void
    {
        $lines = [
            ['Check the change requests waiting for a decision', false, null],
            ['Read the Study Zone strategic plan before Thursday', false, null],
            ['Ask Finance about the missing net amounts on the GIZ tranches', false, null],
            ['Prepare questions for the program managers meeting', false, null],
            ['Follow up on the rejected owner assignment in Tartus', false, null],
            ['Send the Q3 donor report to the PR manager', true, 2],
            ['Confirm the new MEAL Manager slot in notification settings', true, 5],
            ['Review the risk library categories with MEAL', true, 9],
        ];

        foreach ($admins as $admin) {
            $order = (int) UserTodo::query()->where('user_id', $admin->id)->max('sort_order');

            foreach ($lines as [$title, $isDone, $doneDaysAgo]) {
                if (UserTodo::query()->where('user_id', $admin->id)->where('title', $title)->exists()) {
                    continue;
                }

                $admin->todos()->create([
                    'title' => $title,
                    'is_done' => $isDone,
                    'done_at' => $isDone ? $this->today->subDays($doneDaysAgo)->setTime(14, 0) : null,
                    'sort_order' => ++$order,
                ]);
            }
        }
    }

    /**
     * One hidden "centers missing" item per administrator on two proposals,
     * so the attention list offers "show hidden".
     *
     * @param  Collection<int, User>  $admins
     */
    private function seedAttentionDismissals(Collection $admins): void
    {
        $proposalIds = ProposalLocation::query()
            ->where('city_wide', false)
            ->whereDoesntHave('centers')
            ->orderBy('proposal_id')
            ->distinct()
            ->limit(2)
            ->pluck('proposal_id');

        foreach ($admins as $admin) {
            foreach ($proposalIds as $proposalId) {
                ProposalAttentionDismissal::query()->firstOrCreate([
                    'user_id' => $admin->id,
                    'proposal_id' => (int) $proposalId,
                    'item_key' => 'missing-centres',
                ]);
            }
        }
    }

    private function slotHolder(string $slot): ?User
    {
        try {
            $employeeId = Slots::holderOf($slot);
        } catch (Throwable) {
            return null;
        }

        return $employeeId === null ? null : User::query()->where('employee_id', $employeeId)->first();
    }

    private function actAs(User $user): void
    {
        Auth::setUser($user);
    }
}
