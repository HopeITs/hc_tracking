<?php

use App\Enums\IndicatorCollector;
use App\Enums\LineSchedule;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Enums\ResultType;
use App\Events\ProposalStatusChanged;
use App\Listeners\PrefillReportTemplates;
use App\Models\Activity;
use App\Models\AnnualPlan;
use App\Models\Donor;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\NarrativeQuestion;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\Result;
use App\Models\UserNotification;
use App\Support\ReportTemplatePrefiller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->travelTo('2026-10-16 10:00:00');

    $this->program = Program::factory()->create();
    $this->proposal = prefillProposal();
    $this->rowA = prefillRow($this->proposal, $this->program, 180);
    $this->rowB = prefillRow($this->proposal, $this->program, null);
    $this->output = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id, 'proposal_id' => $this->proposal->id]);
});

/**
 * An approved proposal with no place yet.
 */
function prefillProposal(string $begin = '2026-11-15', string $end = '2027-10-20'): Proposal
{
    return Proposal::factory()->create(['status' => ProposalStatus::Approved, 'actual_date_begin' => $begin, 'actual_date_end' => $end]);
}

/**
 * An approved place of the proposal under the program: at one new center, or
 * at the place of $samePlaceAs (a second proposal at an occupied place).
 */
function prefillRow(Proposal $proposal, Program $program, ?int $beneficiaries, ?ProposalLocation $samePlaceAs = null, int $centers = 1): ProposalLocation
{
    return Activity::withoutRecording(function () use ($proposal, $program, $beneficiaries, $samePlaceAs, $centers): ProposalLocation {
        $factory = ProposalLocation::factory()->complete()->approved();
        $attributes = [
            'proposal_id' => $proposal->id,
            'program_id' => $program->id,
            'start_date' => '2026-11-01',
            'end_date' => '2027-10-31',
            'target_beneficiaries' => $beneficiaries,
        ];

        if ($samePlaceAs === null) {
            return $factory->withCenters($centers)->create($attributes)->fresh();
        }

        $row = $factory->create(['city_id' => $samePlaceAs->city_id, 'city_wide' => false, ...$attributes]);
        $row->centers()->create(['center_id' => $samePlaceAs->centerIds()[0]]);

        return $row->fresh();
    });
}

/**
 * A proposal target of the given center on an indicator under the result.
 *
 * @param  array<string, mixed>  $library  library entry attributes, or null for an unlinked indicator
 */
function prefillTarget(Proposal $proposal, Result $result, ProposalLocation $row, ?array $library = []): PlanIndicator
{
    $entry = $library === null ? null : LibraryIndicator::factory()->create($library);
    $indicator = Indicator::factory()->create(['result_id' => $result->id, 'library_indicator_id' => $entry?->id]);

    return PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'proposal_location_id' => $row->id]);
}

function approveForPrefill(Proposal $proposal): void
{
    ProposalStatusChanged::dispatch($proposal->id, ProposalStatus::Submitted, ProposalStatus::Approved, null);
}

function templateOf(ProposalLocation $row): ?ReportTemplate
{
    return templatesOfRow($row)->orderBy('id')->first();
}

test('approving a two-center proposal pre-fills a pending template per center with one pending line per library target', function () {
    $fixedA = prefillTarget($this->proposal, $this->output, $this->rowA, ['denominator_basis' => 'fixed', 'measure' => 'percentage', 'unit' => null, 'collected_by' => IndicatorCollector::Meal]);
    $countA = prefillTarget($this->proposal, $this->output, $this->rowA, ['collected_by' => IndicatorCollector::ProjectTeam]);
    $fixedB = prefillTarget($this->proposal, $this->output, $this->rowB, ['denominator_basis' => 'fixed', 'measure' => 'percentage', 'unit' => null]);

    approveForPrefill($this->proposal);

    foreach ([$this->rowA, $this->rowB] as $row) {
        expect(templateOf($row)?->status)->toBe(ReportTemplateStatus::Pending);
    }

    $lines = ReportTemplateLine::query()->get()->keyBy('plan_indicator_id');
    expect($lines->keys()->sort()->values()->all())->toBe(collect([$fixedA->id, $countA->id, $fixedB->id])->sort()->values()->all());

    $line = $lines[$fixedA->id];
    expect($line->report_template_id)->toBe(templateOf($this->rowA)->id)
        ->and($line->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($line->schedule)->toBe(LineSchedule::LibraryDefault)
        ->and($line->entered_by)->toBe(IndicatorCollector::Meal)
        ->and($line->fixed_denominator)->toBe(180)
        ->and($line->effective_from->toDateString())->toBe('2026-11-01')
        ->and($line->effective_to->toDateString())->toBe('2027-10-01')
        ->and($line->evidenceTypes()->count())->toBe(0);

    expect($lines[$countA->id]->entered_by)->toBe(IndicatorCollector::ProjectTeam)
        ->and($lines[$countA->id]->fixed_denominator)->toBeNull()
        ->and($lines[$fixedB->id]->report_template_id)->toBe(templateOf($this->rowB)->id)
        ->and($lines[$fixedB->id]->fixed_denominator)->toBeNull();
});

test('the result lists unlinked targets and fixed-basis lines with no beneficiaries, and creates no line for the unlinked one', function () {
    $unlinked = prefillTarget($this->proposal, $this->output, $this->rowA, null);
    prefillTarget($this->proposal, $this->output, $this->rowA, ['denominator_basis' => 'fixed', 'measure' => 'percentage', 'unit' => null]);
    $fixedB = prefillTarget($this->proposal, $this->output, $this->rowB, ['denominator_basis' => 'fixed', 'measure' => 'percentage', 'unit' => null]);

    $result = app(ReportTemplatePrefiller::class)->prefillForProposal($this->proposal);

    $missingLine = ReportTemplateLine::query()->where('plan_indicator_id', $fixedB->id)->sole();

    expect($result->unlinkedPlanIndicatorIds)->toBe([$unlinked->id])
        ->and($result->missingFixedDenominatorLineIds)->toBe([$missingLine->id])
        ->and($result->createdTemplateIds)->toHaveCount(2)
        ->and($result->createdLineIds)->toHaveCount(2)
        ->and(ReportTemplateLine::query()->where('plan_indicator_id', $unlinked->id)->exists())->toBeFalse();
});

test('handling the approval twice creates no duplicate template, line or question', function () {
    prefillTarget($this->proposal, $this->output, $this->rowA);
    $listener = app(PrefillReportTemplates::class);
    $event = new ProposalStatusChanged($this->proposal->id, ProposalStatus::Submitted, ProposalStatus::Approved, null);

    $listener->handle($event);
    $counts = [ReportTemplate::query()->count(), ReportTemplateLine::query()->count(), DB::table('report_template_questions')->count()];

    $listener->handle($event);
    $second = app(ReportTemplatePrefiller::class)->prefillForProposal($this->proposal);

    expect([ReportTemplate::query()->count(), ReportTemplateLine::query()->count(), DB::table('report_template_questions')->count()])->toBe($counts)
        ->and($counts[0])->toBe(1)
        ->and($counts[1])->toBe(1)
        ->and($second->createdTemplateIds)->toBe([])
        ->and($second->createdLineIds)->toBe([]);
});

test('a new approved proposal at another place gets its own pending template and leaves the confirmed template and lines alone', function () {
    $first = prefillProposal('2025-01-01', '2026-12-31');
    $firstRow = prefillRow($first, $this->program, 50);
    Activity::withoutRecording(fn () => $firstRow->update(['status' => ProjectStatus::Active]));
    $template = ReportTemplate::factory()->confirmed()->forPlace($firstRow->place(), $first)->create();
    $existing = ReportTemplateLine::factory()->confirmed()->create([
        'report_template_id' => $template->id,
        'plan_indicator_id' => prefillTarget($first, $this->output, $firstRow)->id,
    ]);
    $before = $existing->fresh()->toArray();

    $second = prefillProposal('2026-12-01', '2027-11-30');
    $secondRow = prefillRow($second, $this->program, 70);
    $output = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id, 'proposal_id' => $second->id]);
    $newTarget = prefillTarget($second, $output, $secondRow);

    approveForPrefill($second);

    $added = ReportTemplateLine::query()->where('plan_indicator_id', $newTarget->id)->sole();
    expect($template->fresh()->status)->toBe(ReportTemplateStatus::Confirmed)
        ->and($added->report_template_id)->not->toBe($template->id)
        ->and($added->template->status)->toBe(ReportTemplateStatus::Pending)
        ->and($added->template->proposals()->pluck('proposals.id')->all())->toBe([$second->id])
        ->and($added->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($added->effective_from->toDateString())->toBe('2026-12-01')
        ->and($existing->fresh()->toArray())->toBe($before)
        ->and($firstRow->fresh()->status)->toBe(ProjectStatus::Active);
});

test('a second proposal at an occupied place waits for MEAL and a re-run adds nothing', function () {
    $center = $this->rowA->centerIds()[0];
    $first = prefillProposal();
    $second = prefillProposal();

    foreach ([$first, $second] as $proposal) {
        $row = prefillRow($proposal, $this->program, null, $this->rowA);
        prefillTarget($proposal, Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id, 'proposal_id' => $proposal->id]), $row);
        approveForPrefill($proposal);
    }

    $templates = ReportTemplate::query()->where('center_id', $center)->get();
    expect($templates)->toHaveCount(1)
        ->and($templates->every(fn (ReportTemplate $template): bool => $template->status === ReportTemplateStatus::Pending && $template->proposals()->count() === 1))->toBeTrue();

    approveForPrefill($first);
    expect(ReportTemplate::query()->where('center_id', $center)->count())->toBe(1);
});

test('a proposal with two centers gets a template per center and a shared target is a line in both', function () {
    $proposal = prefillProposal();
    $row = prefillRow($proposal, $this->program, 40, centers: 2);
    $output = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id, 'proposal_id' => $proposal->id]);
    $shared = prefillTarget($proposal, $output, $row);
    $sharedFixed = prefillTarget($proposal, $output, $row, ['denominator_basis' => 'fixed', 'measure' => 'percentage', 'unit' => null]);
    Log::spy();

    $result = app(ReportTemplatePrefiller::class)->prefillForProposal($proposal);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'once per target') && $context['plan_indicator_ids'] === [$sharedFixed->id]);

    $templates = ReportTemplate::query()->where('program_id', $this->program->id)->whereHas('proposals', fn ($query) => $query->whereKey($proposal->id))->get();
    expect($templates)->toHaveCount(2)
        ->and($templates->pluck('center_id')->sort()->values()->all())->toBe(collect($row->centers()->pluck('center_id')->all())->sort()->values()->all())
        ->and(ReportTemplateLine::query()->where('plan_indicator_id', $shared->id)->pluck('report_template_id')->sort()->values()->all())->toBe($templates->pluck('id')->sort()->values()->all())
        ->and(ReportTemplateLine::query()->where('plan_indicator_id', $sharedFixed->id)->pluck('report_template_id')->sort()->values()->all())->toBe($templates->pluck('id')->sort()->values()->all())
        ->and(ReportTemplateLine::query()->where('plan_indicator_id', $sharedFixed->id)->pluck('fixed_denominator')->unique()->values()->all())->toBe([40])
        ->and($result->sharedFixedPlanIndicatorIds)->toBe([$sharedFixed->id]);
});

test('a proposal of an internal donor is pre-filled like any other', function () {
    $internal = Donor::factory()->create(['is_internal' => true]);
    $proposal = prefillProposal();
    $proposal->forceFill(['donor_id' => $internal->id])->save();
    $row = prefillRow($proposal, $this->program, 10, $this->rowA);
    prefillTarget($proposal, Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id, 'proposal_id' => $proposal->id]), $row);

    approveForPrefill($proposal);

    expect(templateOf($row)?->proposals()->pluck('proposals.id')->all())->toBe([$proposal->id]);
});

test('the active bank questions are copied once, when the template is created', function () {
    $monthly = NarrativeQuestion::factory()->monthly()->create(['text_ar' => 'ما أبرز الإنجازات؟', 'text_en' => 'Main achievements?', 'sort_order' => 3]);
    $retired = NarrativeQuestion::factory()->inactive()->create();
    $expected = NarrativeQuestion::query()->active()->ordered()->get();
    prefillTarget($this->proposal, $this->output, $this->rowA);

    approveForPrefill($this->proposal);

    $copies = DB::table('report_template_questions')->where('report_template_id', templateOf($this->rowA)->id)->orderBy('id')->get();
    expect($copies->pluck('narrative_question_id')->all())->toBe($expected->pluck('id')->all())
        ->and($copies->pluck('narrative_question_id')->all())->not->toContain($retired->id);

    $copy = $copies->firstWhere('narrative_question_id', $monthly->id);
    expect([$copy->text_ar, $copy->text_en, $copy->frequency, $copy->sort_order, (bool) $copy->is_active])
        ->toBe(['ما أبرز الإنجازات؟', 'Main achievements?', 'monthly', 3, true]);

    NarrativeQuestion::factory()->create();
    app(ReportTemplatePrefiller::class)->prefillRow($this->rowA);

    expect(DB::table('report_template_questions')->where('report_template_id', templateOf($this->rowA)->id)->count())->toBe($copies->count());
});

test('the HC annual-plan targets at the place get pending lines over the plan year within the proposal dates', function () {
    $plan = AnnualPlan::factory()->create(['program_id' => $this->program->id, 'year' => 2027]);
    $planResult = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $this->program->id]);
    $hcEntry = LibraryIndicator::factory()->create(['code' => 'HC.OP90.1', 'level_ref' => 'OP90']);
    $programEntry = LibraryIndicator::factory()->create(['code' => 'WASH.OP91.1', 'level_ref' => 'OP91', 'program_id' => $this->program->id]);
    $hcTarget = PlanIndicator::factory()->forAnnualPlan($plan)->create([
        'indicator_id' => Indicator::factory()->create(['result_id' => $planResult->id, 'library_indicator_id' => $hcEntry->id])->id,
        ...PlanIndicator::placeColumnsForRow($this->rowA),
    ]);
    $programTarget = PlanIndicator::factory()->forAnnualPlan($plan)->create([
        'indicator_id' => Indicator::factory()->create(['result_id' => $planResult->id, 'library_indicator_id' => $programEntry->id])->id,
        ...PlanIndicator::placeColumnsForRow($this->rowA),
    ]);

    approveForPrefill($this->proposal);

    $line = ReportTemplateLine::query()->where('plan_indicator_id', $hcTarget->id)->sole();
    expect($line->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($line->effective_from->toDateString())->toBe('2027-01-01')
        ->and($line->effective_to->toDateString())->toBe('2027-10-01')
        ->and(ReportTemplateLine::query()->where('plan_indicator_id', $programTarget->id)->exists())->toBeFalse();
});

test('the responsible MEAL officer and the MEAL Manager are told once, only when lines were created', function () {
    $managerId = holdMealManagerSlot();
    $manager = userWithRole('MEAL', $managerId);
    $officerId = insertHrEmployee(firstNameEn: 'Omar');
    $officer = userWithRole('MEAL', $officerId);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forPlace($this->rowA->place())->create(['employee_id' => $officerId]));
    prefillTarget($this->proposal, $this->output, $this->rowA);

    approveForPrefill($this->proposal);
    approveForPrefill($this->proposal);

    $pendingFor = fn ($user) => UserNotification::query()->forUser($user)->get()
        ->filter(fn (UserNotification $row): bool => $row->data['key'] === 'notifications.events.report_template.pending');

    expect($pendingFor($officer)->sole()->data['count'])->toBe(1)
        ->and($pendingFor($officer)->sole()->subject_type)->toBe('report_template')
        ->and($pendingFor($officer)->sole()->subject_id)->toBe(ReportTemplate::query()->sole()->id)
        ->and($pendingFor($manager)->sole()->data['count'])->toBe(1);
});

test('the MEAL Manager responsible by fallback is told once', function () {
    $manager = userWithRole('MEAL', holdMealManagerSlot());
    prefillTarget($this->proposal, $this->output, $this->rowA);

    approveForPrefill($this->proposal);

    expect(UserNotification::query()->forUser($manager)->get()
        ->filter(fn (UserNotification $row): bool => $row->data['key'] === 'notifications.events.report_template.pending')
        ->sole()->data['count'])->toBe(1);
});

test('a move to any status but approved pre-fills nothing', function () {
    prefillTarget($this->proposal, $this->output, $this->rowA);

    ProposalStatusChanged::dispatch($this->proposal->id, ProposalStatus::ProposalReview, ProposalStatus::Submitted, null);

    expect(app(PrefillReportTemplates::class)->shouldQueue(new ProposalStatusChanged($this->proposal->id, ProposalStatus::Approved, ProposalStatus::Active, null)))->toBeFalse()
        ->and(ReportTemplate::query()->count())->toBe(0);
});

test('a place with no line to plan gets no template, and its unlinked targets are still listed', function () {
    $unlinked = prefillTarget($this->proposal, $this->output, $this->rowA, null);

    $result = app(ReportTemplatePrefiller::class)->prefillForProposal($this->proposal);

    expect(ReportTemplate::query()->count())->toBe(0)
        ->and($result->createdTemplateIds)->toBe([])
        ->and($result->unlinkedPlanIndicatorIds)->toBe([$unlinked->id])
        ->and(app(ReportTemplatePrefiller::class)->previewRow($this->rowA))
        ->toMatchArray(['hasTemplate' => false, 'createsTemplate' => false, 'newLinePlanIndicatorIds' => []]);
});

test('a re-run fills the fixed_denominator of a pending line once the beneficiaries are entered, and leaves a confirmed line alone', function () {
    $fixed = ['denominator_basis' => 'fixed', 'measure' => 'percentage', 'unit' => null];
    $pendingTarget = prefillTarget($this->proposal, $this->output, $this->rowB, $fixed);
    $confirmedTarget = prefillTarget($this->proposal, $this->output, $this->rowB, $fixed);
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillRow($this->rowB);
    $pending = ReportTemplateLine::query()->where('plan_indicator_id', $pendingTarget->id)->sole();
    $confirmed = ReportTemplateLine::query()->where('plan_indicator_id', $confirmedTarget->id)->sole();
    $confirmed->forceFill(['status' => ReportTemplateLineStatus::Confirmed])->save();

    $this->rowB->update(['target_beneficiaries' => 240]);

    expect($prefiller->previewRow($this->rowB)['refreshedLineIds'])->toBe([$pending->id])
        ->and($pending->fresh()->fixed_denominator)->toBeNull();

    $result = $prefiller->prefillRow($this->rowB);

    expect($result->refreshedLineIds)->toBe([$pending->id])
        ->and($result->createdLineIds)->toBe([])
        ->and($pending->fresh()->fixed_denominator)->toBe(240)
        ->and($confirmed->fresh()->fixed_denominator)->toBeNull()
        ->and($prefiller->prefillRow($this->rowB)->refreshedLineIds)->toBe([]);
});
