<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\AnnualPlans\AddPlanActivity;
use App\Actions\AnnualPlans\ChooseActivityPlanActivities;
use App\Actions\AnnualPlans\CreateActivityPlan;
use App\Actions\AnnualPlans\ManageActivityPlanFollowUps;
use App\Actions\AnnualPlans\ManagePlanMilestones;
use App\Actions\AnnualPlans\ManagePlanUpdateFiles;
use App\Actions\AnnualPlans\ReviewActivityPlan;
use App\Actions\AnnualPlans\ReviewPlanUpdate;
use App\Actions\AnnualPlans\SaveActivityPlanItem;
use App\Actions\AnnualPlans\SavePlanUpdate;
use App\Actions\AnnualPlans\SendPlanUpdate;
use App\Actions\AnnualPlans\SubmitActivityPlan;
use App\Actions\Results\CopyResultTree;
use App\Enums\ActivityKind;
use App\Enums\CountUnit;
use App\Enums\FollowUpTrigger;
use App\Enums\PlanWeekStatus;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\ActivityPlan;
use App\Models\ActivityPlanItem;
use App\Models\PlanUpdate;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\User;
use App\Support\ActivityPlanScope;
use App\Support\MealCoverage;
use App\Support\PlanExecution;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Fills the annual activity plans so every plan page, review queue and Desk
 * panel has something to show: plans in every state (a fresh draft, a draft
 * half-way through step 3, one with MEAL, one sent back, live ones) and, on
 * the live plans, monthly updates in every review state (draft, sent, with a
 * question, answered, approved by the officer, reviewed by the MEAL manager,
 * seen by the program manager, returned by either reviewer, and a month that
 * was returned and sent again). Approving a plan writes its activity
 * calendar (activity_schedules); MEAL's follow-up tasks fire as updates are
 * sent; live plans also carry checkpoints (activity_plan_milestones).
 *
 * Everything goes through the real App\Actions\AnnualPlans actions, with the
 * clock moved to when each step would really happen, so dates, statuses and
 * the live plan agree. It reuses existing proposals, location rows and
 * HR-synced users (never creates HR people). Where a proposal has no logframe
 * activities yet, it copies the program framework into the proposal and adds
 * the activities the way step 2's "+ Add activity" does. Notifications the
 * actions send are swallowed.
 *
 * Not part of DatabaseSeeder. Run it by hand:
 *
 *     php artisan db:seed --class=AnnualPlanShowcaseSeeder
 *
 * Safe to run again: a proposal's plan for a program that already exists is
 * left as it is.
 */
class AnnualPlanShowcaseSeeder extends Seeder
{
    private User $planner;

    private User $mealManager;

    private CarbonImmutable $realNow;

    public function run(): void
    {
        $this->realNow = CarbonImmutable::now();
        $clock = Carbon::getTestNow();
        $admins = User::query()->role('Super Admin')->orderBy('id')->get();

        if ($admins->isEmpty()) {
            $this->command?->warn('No Super Admin user: nothing seeded.');

            return;
        }

        $this->planner = $admins->first();
        $slotHolder = MealCoverage::mealManagerEmployeeId();
        $this->mealManager = ($slotHolder === null ? null : User::query()->where('employee_id', $slotHolder)->first())
            ?? $admins->last();

        $notifications = Notification::getFacadeRoot();
        Notification::fake();
        $previousUser = Auth::user();
        Auth::setUser($this->planner);

        try {
            Activity::withoutRecording(function (): void {
                foreach ($this->scenarios() as $scenario) {
                    $this->seedScenario($scenario);
                }
            });
        } finally {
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
     * One plan per proposal and program, each left in a different state.
     *
     * @return list<array{proposal: string, program: int, state: string, activities: list<array{0: string, 1: bool}>, fates?: list<array<string, string>>, followUps?: list<array{0: string, 1: string}>, milestones?: bool}>
     */
    private function scenarios(): array
    {
        $microProject = [
            ['Run business-skills training sessions for new entrepreneurs.', false],
            ['Coach entrepreneurs during on-site visits to their projects.', false],
            ['Hold the micro-grant award ceremony.', true],
        ];
        $childrenUniversity = [
            ['Run weekly science and art workshops for children.', false],
            ['Hold the end-of-term children\'s exhibition.', true],
        ];

        return [
            // Live, six centres: every review state on October and November.
            ['proposal' => 'micro-projects-cp', 'program' => 2, 'state' => 'approved', 'activities' => $microProject, 'milestones' => true,
                'followUps' => [['start', 'Check the attendance sheets of the first sessions'], ['finish', 'Run the end-of-activity satisfaction survey']],
                'fates' => [
                    ['oct' => 'returned_meal_pm'],
                    ['oct' => 'seen_note', 'nov' => 'reviewed'],
                    ['oct' => 'officer', 'nov' => 'sent_question'],
                    ['oct' => 'seen', 'nov' => 'returned_officer'],
                    ['oct' => 'seen', 'nov' => 'returned_meal_officer'],
                    ['oct' => 'reviewed', 'nov' => 'answered'],
                ]],
            // Live, two centres run by their own project managers.
            ['proposal' => 'children-university-emergency-response', 'program' => 10, 'state' => 'approved', 'activities' => $childrenUniversity, 'milestones' => true,
                'followUps' => [['middle', 'Observe one workshop and fill in the quality checklist']],
                'fates' => [
                    ['oct' => 'seen', 'nov' => 'draft'],
                    ['oct' => 'seen', 'nov' => 'sent'],
                ]],
            // Live since June, one centre.
            ['proposal' => 'micro-projects-homs-acn', 'program' => 2, 'state' => 'approved', 'activities' => $microProject, 'milestones' => true,
                'fates' => [['oct' => 'officer', 'nov' => 'draft']]],
            // Live and finished: every month seen.
            ['proposal' => 'school-to-school-cp', 'program' => 6, 'state' => 'approved', 'activities' => [
                ['Run after-school tutoring sessions in partner schools.', false],
                ['Hold the school-twinning exchange day.', true],
            ], 'fates' => [[]]],
            // With MEAL, follow-up tasks already attached.
            ['proposal' => 'children-university-homs-missio-austria', 'program' => 10, 'state' => 'in_review', 'activities' => $childrenUniversity,
                'followUps' => [['start', 'Visit the first workshop and confirm the registration list']]],
            ['proposal' => 'al-wadi-training-center-giz', 'program' => 1, 'state' => 'in_review', 'activities' => []],
            // Sent back by MEAL with a reason.
            ['proposal' => 'children-university-aleppo-mcc', 'program' => 10, 'state' => 'sent_back', 'activities' => $childrenUniversity],
            // Drafts: one half-way through step 3, one just started.
            ['proposal' => 'adisc-mcc', 'program' => 7, 'state' => 'draft_step3', 'activities' => [
                ['Run inclusive-education training for teachers.', false],
                ['Provide home-based therapy sessions for children with disabilities.', false],
                ['Hold the community awareness day on disability rights.', true],
            ]],
            ['proposal' => 'family-to-family-cp', 'program' => 4, 'state' => 'draft_step1', 'activities' => []],
        ];
    }

    /**
     * @param  array{proposal: string, program: int, state: string, activities: list<array{0: string, 1: bool}>, fates?: list<array<string, string>>, followUps?: list<array{0: string, 1: string}>, milestones?: bool}  $scenario
     */
    private function seedScenario(array $scenario): void
    {
        $proposal = Proposal::query()->where('slug', $scenario['proposal'])->first();

        if ($proposal === null || ! Program::query()->whereKey($scenario['program'])->exists()) {
            $this->command?->warn("Skipped {$scenario['proposal']}: proposal or program missing.");

            return;
        }

        if (ActivityPlan::query()->where('proposal_id', $proposal->id)->where('program_id', $scenario['program'])->exists()) {
            $this->command?->line("Plan for {$scenario['proposal']} exists, left as it is.");

            return;
        }

        $months = (new ActivityPlan(['proposal_id' => $proposal->id, 'program_id' => $scenario['program']]))->calendar()->months();
        $start = $months[0];

        DB::transaction(function () use ($scenario, $proposal, $start): void {
            $this->at($start->subDays(30));
            $plan = app(CreateActivityPlan::class)->handle($this->planner, $proposal->id, $scenario['program']);

            if ($scenario['state'] === 'draft_step1') {
                return;
            }

            $this->at($start->subDays(25));
            $this->ensureActivities($plan, $scenario['activities']);
            $plan = app(ChooseActivityPlanActivities::class)->handle($this->planner, $plan, ActivityPlanScope::activityIds($plan));

            $this->at($start->subDays(20));
            $this->detailItems($plan, $scenario['state'] === 'draft_step3');

            if ($scenario['state'] === 'draft_step3') {
                return;
            }

            $this->at($start->subDays(15));
            $plan = app(SubmitActivityPlan::class)->handle($this->planner, $plan->refresh());

            $this->at($start->subDays(12));
            foreach ($scenario['followUps'] ?? [] as $index => [$trigger, $description]) {
                $items = $plan->items()->get();
                app(ManageActivityPlanFollowUps::class)->add($this->mealManager, $plan, $items[$index % $items->count()]->id, FollowUpTrigger::from($trigger)->value, $description);
            }

            if ($scenario['state'] === 'sent_back') {
                app(ReviewActivityPlan::class)->sendBack($this->mealManager, $plan, 'The workshops need a session length and the exhibition week clashes with the exam period. Please move it and send the plan again.');

                return;
            }

            if ($scenario['state'] === 'in_review') {
                return;
            }

            $this->at($start->subDays(10));
            $plan = app(ReviewActivityPlan::class)->approve($this->mealManager, $plan);

            if ($scenario['milestones'] ?? false) {
                $this->milestones($plan);
            }

            $this->updates($plan, $scenario['fates'] ?? []);
        });

        $this->command?->info("Seeded the {$scenario['state']} plan of {$scenario['proposal']}.");
    }

    /**
     * Give the proposal logframe activities of the plan's program: reuse
     * those it has; otherwise copy the program framework in (when the
     * proposal has none) and add the activities under its outputs.
     *
     * @param  list<array{0: string, 1: bool}>  $activities
     */
    private function ensureActivities(ActivityPlan $plan, array $activities): void
    {
        if (ActivityPlanScope::activityIds($plan) !== [] || $activities === []) {
            return;
        }

        $proposal = $plan->proposal()->firstOrFail();
        $parents = $this->parentsFor($plan);

        if ($parents === []) {
            $roots = Result::query()->programFramework()->where('program_id', $plan->program_id)->whereNull('parent_id')->orderBy('id')->get();

            foreach ($roots as $root) {
                if (! $proposal->results()->where('copied_from_id', $root->id)->exists()) {
                    app(CopyResultTree::class)->handle($root, $proposal);

                    break;
                }
            }

            $parents = $this->parentsFor($plan);
        }

        foreach ($activities as $index => [$statement, $singleWeek]) {
            if ($parents === []) {
                return;
            }

            app(AddPlanActivity::class)->handle($this->planner, $plan, $statement, $parents[$index % count($parents)], $singleWeek);
        }
    }

    /**
     * The proposal's outputs (else outcomes) an activity of the plan can sit under.
     *
     * @return list<int>
     */
    private function parentsFor(ActivityPlan $plan): array
    {
        foreach ([ResultType::Output, ResultType::Outcome] as $type) {
            $ids = Result::query()->where('proposal_id', $plan->proposal_id)->where('type', $type->value)
                ->where(fn ($query) => $query->whereNull('program_id')->orWhere('program_id', $plan->program_id))
                ->orderBy('id')->pluck('id')->map(fn (int|string $id): int => (int) $id)->all();

            if ($ids !== []) {
                return array_values($ids);
            }
        }

        return [];
    }

    /**
     * Step 3: batches spread over the plan's weeks, every governorate,
     * marked Ready. A half-done draft leaves the last activity without counts.
     */
    private function detailItems(ActivityPlan $plan, bool $leaveOneUnfinished): void
    {
        $plan->load('items.activity');
        $mondays = $plan->calendar()->mondays();
        $weeks = count($mondays);
        $cities = ActivityPlanScope::cityIds($plan);
        $items = $plan->items->values();

        foreach ($items as $index => $item) {
            /** @var ActivityPlanItem $item */
            $isEvent = $item->activity?->activity_kind === ActivityKind::Event;
            $unfinished = $leaveOneUnfinished && $index === $items->count() - 1;
            $batches = [];

            if ($isEvent) {
                foreach (array_unique([intdiv($weeks, 4), intdiv($weeks * 3, 4)]) as $at) {
                    $batches[] = ['start' => $mondays[$at]->toDateString(), 'end' => null, 'count' => $unfinished ? null : 1, 'hours' => null];
                }
            } else {
                $parts = $weeks >= 30 ? 3 : ($weeks >= 12 ? 2 : 1);
                $length = intdiv($weeks, $parts);

                for ($part = 0; $part < $parts; $part++) {
                    $first = $part * $length + ($index % 2);
                    $last = min($weeks - 1, $first + max(0, $length - 2));
                    $batches[] = [
                        'start' => $mondays[min($first, $weeks - 1)]->toDateString(),
                        'end' => $mondays[$last]->toDateString(),
                        'count' => $unfinished ? null : 2 * ($last - min($first, $weeks - 1) + 1),
                        'hours' => 2,
                    ];
                }
            }

            app(SaveActivityPlanItem::class)->handle($this->planner, $item, [
                'single_week' => $isEvent,
                'unit' => ($isEvent ? CountUnit::Event : CountUnit::Session)->value,
                'unit_other' => null,
                'cities' => $cities,
                'expected_people' => $isEvent ? 200 : 60 + 20 * $index,
                'note' => $isEvent ? 'Families and local partners are invited.' : 'Groups of about fifteen, morning and afternoon shifts.',
                'batches' => $batches,
            ], ! $unfinished);
        }
    }

    /**
     * Checkpoints of a live plan: one reached, one missed, one coming up
     * (with a supporting task).
     */
    private function milestones(ActivityPlan $plan): void
    {
        $action = app(ManagePlanMilestones::class);
        $today = $this->realNow;
        $this->at($plan->approved_at?->toImmutable() ?? $today);

        $reached = $action->save($this->planner, $plan, null, ['title' => 'Centres staffed and trainers briefed', 'description' => 'Every centre has its trainers in place and the curriculum shared.', 'due_date' => $today->subDays(40)->toDateString(), 'measure' => 'checkpoint']);
        $action->setCompleted($this->planner, $plan, $reached->id, true);
        $action->save($this->planner, $plan, null, ['title' => 'Mid-year beneficiary survey finished', 'description' => 'Survey a sample of participants in each centre.', 'due_date' => $today->subDays(8)->toDateString(), 'measure' => 'checkpoint']);
        $upcoming = $action->save($this->planner, $plan, null, ['title' => 'Year-end review held with the centres', 'description' => null, 'due_date' => $today->addDays(12)->toDateString(), 'measure' => 'checkpoint']);
        $action->addTask($this->planner, $plan, $upcoming->id, ['title' => 'Book the venue for the year-end review', 'due_date' => $today->addDays(5)->toDateString(), 'assignees' => []]);
    }

    /**
     * Monthly updates of every centre: each month that has ended is seen,
     * except the last two, which take the scenario's fate for that centre.
     *
     * @param  list<array<string, string>>  $fates
     */
    private function updates(ActivityPlan $plan, array $fates): void
    {
        $locations = PlanExecution::for($plan->fresh())->locations();
        $ended = array_values(array_filter($plan->calendar()->months(), fn (CarbonImmutable $month): bool => $month->addMonth()->lte($this->realNow)));

        foreach ($locations as $position => $location) {
            $fate = $fates[$position] ?? null;

            if ($fate === null) {
                continue;
            }

            foreach ($ended as $index => $month) {
                $key = strtolower($month->format('M'));

                $outcome = match (true) {
                    isset($fate[$key]) => $fate[$key],
                    $index === 2 && $position === 0 => 'seen_after_return',
                    $index % 4 === 1 => 'seen_note',
                    default => 'seen',
                };

                $this->update($plan, $location, $month, $outcome);

                if (! in_array($outcome, ['seen', 'seen_note', 'seen_after_return', 'reviewed', 'officer'], true)) {
                    break;
                }
            }
        }
    }

    /**
     * One centre's update for one month, walked through the review chain to
     * the given outcome.
     */
    private function update(ActivityPlan $plan, ProposalLocation $location, CarbonImmutable $month, string $outcome): void
    {
        $projectManager = $this->projectManagerOf($location);
        $officer = $this->officerOf($location);
        $programManager = $this->programManagerOf($plan);
        $review = app(ReviewPlanUpdate::class);
        $opens = $month->addMonth();

        $this->at($month->addDays(24));
        $update = app(SavePlanUpdate::class)->handle($projectManager, $plan, $location, $month, $this->draft($plan, $location, $month, false));
        $this->attachFiles($projectManager, $plan, $location, $month);

        if ($outcome === 'draft') {
            return;
        }

        $this->at($opens->addDays(1)->setTime(9, 30));
        $update = app(SendPlanUpdate::class)->handle($projectManager, $update->refresh());

        if ($outcome === 'sent') {
            return;
        }

        if (in_array($outcome, ['sent_question', 'answered'], true)) {
            $this->at($opens->addDays(2)->setTime(11, 0));
            $review->ask($officer, $update, 'The attendance sheet lists fewer girls than the beneficiaries row. Which number is right?');

            if ($outcome === 'answered') {
                $this->at($opens->addDays(2)->setTime(15, 20));
                $review->answer($projectManager, $update, 'The row is right: six girls joined in the last week and signed the second sheet, which is now attached.');
            }

            return;
        }

        if ($outcome === 'returned_officer' || $outcome === 'seen_after_return') {
            $this->at($opens->addDays(3)->setTime(10, 0));
            $update = $review->officerReturn($officer, $update, 'The challenges section is too general. Please say which sessions the power cuts affected and what you did about it.');

            if ($outcome === 'returned_officer') {
                return;
            }

            $this->at($opens->addDays(4)->setTime(12, 0));
            $update = app(SavePlanUpdate::class)->handle($projectManager, $plan, $location, $month, $this->draft($plan, $location, $month, true));
            $update = app(SendPlanUpdate::class)->handle($projectManager, $update->refresh());
        }

        $this->at($opens->addDays(5)->setTime(10, 0));
        $update = $review->officerApprove($officer, $update, 'Spoke with five participants by phone; all confirmed the sessions and asked for more practical exercises. No complaints were received.');

        if ($outcome === 'officer') {
            return;
        }

        $this->at($opens->addDays(7)->setTime(13, 0));

        if ($outcome === 'returned_meal_pm' || $outcome === 'returned_meal_officer') {
            $review->mealReturn($this->mealManager, $update, $outcome === 'returned_meal_pm'
                ? 'The number of sessions done does not match the attendance sheets. Please correct the numbers.'
                : 'The accountability note needs the feedback from the complaints box as well.', $outcome === 'returned_meal_pm' ? 'center_responsible' : 'officer');

            return;
        }

        $update = $review->mealReviewed($this->mealManager, $update);

        if ($outcome === 'reviewed') {
            return;
        }

        $this->at($opens->addDays(9)->setTime(16, 0));
        $review->markSeen($programManager, $update, $outcome === 'seen_note' ? 'Good month. Please share the photos with the media team.' : null);
    }

    /**
     * What the project manager enters: a status for each planned Monday, the
     * number done per batch, the three written sections and beneficiaries.
     *
     * @return array<string, mixed>
     */
    private function draft(ActivityPlan $plan, ProposalLocation $location, CarbonImmutable $month, bool $revised): array
    {
        $execution = PlanExecution::for($plan->fresh());
        $mondays = $execution->calendar->mondaysOf($month);
        $weeks = [];
        $numbers = [];

        foreach ($execution->batchesFor($location, $month) as $row) {
            $batch = $row['batch'];
            $ran = 0;

            foreach ($mondays as $monday) {
                if (! $monday->betweenIncluded($batch->start_week, $batch->end_week)) {
                    continue;
                }

                $status = match (true) {
                    $batch->start_week->equalTo($batch->end_week) => PlanWeekStatus::Conducted,
                    $monday->equalTo($batch->start_week) => PlanWeekStatus::Started,
                    $monday->equalTo($batch->end_week) => PlanWeekStatus::Completed,
                    default => PlanWeekStatus::Ongoing,
                };
                $weeks[$batch->id.'|'.$monday->toDateString()] = ['status' => $status->value, 'reason' => null, 'new_week' => null];
                $ran++;
            }

            $numbers[$batch->id] = $batch->start_week->equalTo($batch->end_week) ? 1 : 2 * $ran;
        }

        $seed = $location->id * 31 + $month->month * 7;
        $males = 18 + $seed % 23;
        $females = 20 + $seed % 19;

        return [
            'weeks' => $weeks,
            'numbers' => $numbers,
            'activities_implemented' => 'In '.$month->format('F').' the centre ran its planned sessions with steady attendance; trainers covered the planned modules and held one review day.',
            'challenges' => $revised ? 'Power cuts on the 9th and 16th cut the afternoon sessions to one hour; we added two make-up sessions on Saturdays. Transport costs kept a few participants from the outer villages away.' : 'Power cuts shortened two afternoon sessions; transport costs kept a few participants from the outer villages away.',
            'next_month' => 'Continue the sessions, follow up absent participants by phone and prepare the materials for the next batch.',
            'males' => $males,
            'females' => $females,
            'with_disability' => $seed % 5,
        ];
    }

    /**
     * Two small PDFs per update, through the same action as the upload box.
     */
    private function attachFiles(User $projectManager, ActivityPlan $plan, ProposalLocation $location, CarbonImmutable $month): void
    {
        $hasFiles = PlanUpdate::query()->where('activity_plan_id', $plan->id)->where('proposal_location_id', $location->id)
            ->where('month', $month->toDateString())->whereHas('files')->exists();

        if ($hasFiles) {
            return;
        }

        foreach (['attendance-sheet', 'activity-photos'] as $name) {
            $path = tempnam(sys_get_temp_dir(), 'plan-update-');
            file_put_contents($path, $this->pdf(ucfirst(str_replace('-', ' ', $name)).' - '.$location->label().' - '.$month->format('F Y')));

            try {
                app(ManagePlanUpdateFiles::class)->add($projectManager, $plan, $location, $month, new UploadedFile($path, $name.'-'.$month->format('Y-m').'.pdf', 'application/pdf', null, true));
            } finally {
                @unlink($path);
            }
        }
    }

    /**
     * A one-page PDF with a single line of text.
     */
    private function pdf(string $line): string
    {
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], preg_replace('/[^\x20-\x7E]/', '', $line) ?? '');
        $stream = "BT /F1 14 Tf 72 760 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($number + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /**
     * The centre's project manager (the row's responsible employee), else the planner.
     */
    private function projectManagerOf(ProposalLocation $location): User
    {
        return $this->userOf($location->responsible_employee_id) ?? $this->planner;
    }

    /**
     * The centre's MEAL officer, else the MEAL manager.
     */
    private function officerOf(ProposalLocation $location): User
    {
        foreach (MealCoverage::responsibleForLocation($location) as $employeeId) {
            if (($user = $this->userOf($employeeId)) !== null) {
                return $user;
            }
        }

        return $this->mealManager;
    }

    /**
     * The program's manager, else the planner.
     */
    private function programManagerOf(ActivityPlan $plan): User
    {
        return $this->userOf(Program::query()->whereKey($plan->program_id)->value('manager_id')) ?? $this->planner;
    }

    private function userOf(int|string|null $employeeId): ?User
    {
        return $employeeId === null ? null : User::query()->where('employee_id', $employeeId)->first();
    }

    /**
     * Move the clock to when a step happens, never past the real now.
     */
    private function at(CarbonImmutable $moment): void
    {
        Carbon::setTestNow($moment->gt($this->realNow) ? $this->realNow : $moment);
    }
}
