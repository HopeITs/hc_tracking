<?php

use App\Actions\ReportTemplates\ConfirmReportTemplate;
use App\Actions\ReportTemplates\RetireReportTemplateLine;
use App\Actions\ReportTemplates\SaveReportTemplateLine;
use App\Enums\AssignmentStatus;
use App\Enums\CollectionFrequency;
use App\Enums\IndicatorCollector;
use App\Enums\LineSchedule;
use App\Enums\LocationState;
use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\HrEmployee;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\ReportTemplateLine;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\ProposalLocationRows;
use App\Support\Reporting\ReportPlace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
| ConfirmReportTemplate, SaveReportTemplateLine and RetireReportTemplateLine
| (contracts.md §12.4, T33). Confirmation marks the template gate of the
| funded, accepted centers at the template's place (spec 2026-12-09), in the
| same transaction; on a center past that gate it records
| report_template.lines_added for the responsible instead.
*/

beforeEach(fn () => $this->travelTo('2026-10-14 10:00:00'));

/**
 * A pending template with one pending, library-linked monthly line on a
 * center of a funded proposal with an acknowledged responsible.
 *
 * Y-17: the place is the proposal's **location row** at the template's place,
 * and that row's template gate is what confirmation passes. `$state` is
 * `approved` (waiting for its template), `active` (template already
 * confirmed, proposal active) or `draft` (the test sets the responsible's
 * answer itself).
 *
 * @return array{proposal: Proposal, row: ProposalLocation, template: ReportTemplate, line: ReportTemplateLine}
 */
function rtFixture(string $state = 'approved', CollectionFrequency $frequency = CollectionFrequency::Monthly): array
{
    $proposal = Activity::withoutRecording(fn (): Proposal => Proposal::factory()->create([
        'name' => 'Winter WASH',
        'status' => $state === 'active' ? ProposalStatus::Active : ProposalStatus::Approved,
        'actual_date_begin' => '2026-11-01',
        'actual_date_end' => '2027-10-31',
    ]));

    // Created while recording: the assignment that the responsible
    // acknowledges comes from the row's own hooks (Y-17).
    $row = ProposalLocation::factory()->complete()->approved()->withCenters()->create([
        'proposal_id' => $proposal->id,
        'template_confirmed_at' => $state === 'active' ? '2026-10-01 09:00:00' : null,
        'target_beneficiaries' => 100,
    ]);
    $row->currentAssignment('responsible_employee_id')?->forceFill(['status' => AssignmentStatus::Acknowledged])->save();
    $row = $row->fresh();

    ['template' => $template, 'line' => $line] = Activity::withoutRecording(function () use ($row, $proposal, $frequency): array {
        $template = ReportTemplate::factory()->forPlace($row->place(), $proposal)->create();

        return ['template' => $template, 'line' => rtLine($template, $proposal, $frequency)];
    });

    return ['row' => $row, 'proposal' => $proposal, 'template' => $template, 'line' => $line];
}

/**
 * A pending line on the template for a new target of the proposal, linked to
 * a library entry of the given frequency unless $linked is false.
 *
 * @param  array<string, mixed>  $attributes
 */
function rtLine(ReportTemplate $template, Proposal $proposal, CollectionFrequency $frequency = CollectionFrequency::Monthly, bool $linked = true, array $attributes = []): ReportTemplateLine
{
    return Activity::withoutRecording(function () use ($template, $proposal, $frequency, $linked, $attributes): ReportTemplateLine {
        $library = $linked ? LibraryIndicator::factory()->create(['frequency' => $frequency]) : null;
        $indicator = Indicator::factory()->create(['library_indicator_id' => $library?->id]);
        $target = PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'proposal_location_id' => $proposal->locations()->value('id')]);

        return ReportTemplateLine::factory()->create([
            'report_template_id' => $template->id,
            'plan_indicator_id' => $target->id,
            'effective_from' => '2026-11-01',
            'effective_to' => '2027-10-01',
            ...$attributes,
        ]);
    });
}

/**
 * @param  list<int>  $lineIds
 */
function rtConfirm(User $actor, ReportTemplate $template, array $lineIds): ReportTemplate
{
    test()->actingAs($actor);

    return app(ConfirmReportTemplate::class)->handle($template, $lineIds);
}

/**
 * The first validation message, or null when the call went through.
 */
function rtRefusal(callable $call): ?string
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return collect($exception->errors())->flatten()->first();
    }

    return null;
}

/**
 * A complete SaveReportTemplateLine submission for the line, unless overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rtLineInput(ReportTemplateLine $line, array $overrides = []): array
{
    return [
        'schedule' => 'monthly',
        'schedule_months' => [],
        'once_after_months' => null,
        'entered_by' => 'project_team',
        'evidence_type_ids' => [],
        'fixed_denominator' => null,
        'expected_updated_at' => $line->updated_at?->toDateTimeString(),
        ...$overrides,
    ];
}

function rtCoverRow(ProposalLocation $row, int $employeeId): void
{
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forPlace($row->place())->create(['employee_id' => $employeeId]));
}

test('confirming a line on a center waiting for its template passes the gate once, activates the proposal and dispatches after the commit', function () {
    $actor = mealManager();
    ['row' => $row, 'proposal' => $proposal, 'template' => $template, 'line' => $line] = rtFixture();
    $owner = userWithRole('Team Member', $row->responsible_employee_id);

    $confirmed = rtConfirm($actor, $template, [$line->id]);

    expect($confirmed->status)->toBe(ReportTemplateStatus::Confirmed)
        ->and($template->fresh()->status)->toBe(ReportTemplateStatus::Confirmed)
        ->and($template->fresh()->confirmed_by)->toBe($actor->id)
        ->and($line->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed)
        ->and($line->fresh()->confirmed_by)->toBe($actor->id)
        ->and($line->fresh()->confirmed_at)->not->toBeNull()
        ->and($row->fresh()->isWaitingForTemplate())->toBeFalse()
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Active)
        ->and(Activity::query()->where('event', 'report_template.confirmed')->count())->toBe(1)
        ->and(Activity::query()->where('event', 'report_template.lines_added')->exists())->toBeFalse()
        ->and(sentencesFor($owner))->toContain($actor->name.' confirmed the report template of “'.$template->fresh()->program->name.'”');

});

test('a confirmation rolled back by its caller confirms no center and dispatches nothing', function () {
    $actor = mealManager();
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();

    expect(fn () => DB::transaction(function () use ($actor, $template, $line): void {
        rtConfirm($actor, $template, [$line->id]);

        throw new RuntimeException('caller failed');
    }))->toThrow(RuntimeException::class);

    expect($row->fresh()->isWaitingForTemplate())->toBeTrue()
        ->and($template->fresh()->status)->toBe(ReportTemplateStatus::Pending)
        ->and($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending);

});

test('a template at a place confirms the center of its row through the bridge, and one with no center there only confirms', function () {
    $actor = mealManager();
    ['row' => $row, 'proposal' => $proposal] = rtFixture();
    $place = new ReportPlace((int) $row->city_id, (int) $row->program_id, $row->centers()->value('center_id'), false);
    $template = ReportTemplate::factory()->forPlace($place, $proposal)->create();
    $line = Activity::withoutRecording(fn () => ReportTemplateLine::factory()->create([
        'report_template_id' => $template->id,
        'plan_indicator_id' => PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => Indicator::factory()->create(['library_indicator_id' => LibraryIndicator::factory()->create()->id])->id, 'proposal_location_id' => $row->id])->id,
        'effective_from' => '2026-11-01',
        'effective_to' => '2027-10-01',
    ]));

    rtConfirm($actor, $template, [$line->id]);

    $confirmedAt = $row->fresh()->template_confirmed_at;

    expect($template->fresh()->status)->toBe(ReportTemplateStatus::Confirmed)
        ->and($confirmedAt)->not->toBeNull();

    $other = ReportTemplate::factory()->forPlace(new ReportPlace((int) $row->city_id, (int) $row->program_id, insertHrCenter((int) $row->city_id, 'No project '.Str::random(4)), false), $proposal)->create();
    $otherLine = Activity::withoutRecording(fn () => ReportTemplateLine::factory()->create([
        'report_template_id' => $other->id,
        'plan_indicator_id' => PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => Indicator::factory()->create(['library_indicator_id' => LibraryIndicator::factory()->create()->id])->id, 'proposal_location_id' => $row->id])->id,
        'effective_from' => '2026-11-01',
        'effective_to' => '2027-10-01',
    ]));

    rtConfirm($actor, $other, [$otherLine->id]);

    expect($other->fresh()->status)->toBe(ReportTemplateStatus::Confirmed)
        ->and($row->fresh()->template_confirmed_at)->toEqual($confirmedAt);
});

test('confirming no line is refused and writes nothing', function () {
    $actor = mealManager();
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    $activities = Activity::query()->count();

    expect(rtRefusal(fn () => rtConfirm($actor, $template, [])))->toBe(__('report_templates.confirm_at_least_one'))
        ->and($template->fresh()->status)->toBe(ReportTemplateStatus::Pending)
        ->and($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue()
        ->and(Activity::query()->count())->toBe($activities);

});

test('a line whose library frequency has no automatic months is refused on library_default, with the whole batch', function (CollectionFrequency $frequency) {
    $actor = mealManager();
    ['row' => $row, 'proposal' => $proposal, 'template' => $template, 'line' => $monthly] = rtFixture();
    $seasonal = rtLine($template, $proposal, $frequency);

    expect(rtRefusal(fn () => rtConfirm($actor, $template, [$monthly->id, $seasonal->id])))->toBe(__('report_templates.choose_measurement_months'))
        ->and($monthly->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($seasonal->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
})->with([
    'per season' => CollectionFrequency::PerSeason,
    'baseline-endline' => CollectionFrequency::BaselineEndline,
    'one time' => CollectionFrequency::OneTime,
]);

test('a per-season line with chosen months confirms', function () {
    $actor = mealManager();
    ['template' => $template] = rtFixture();
    $proposal = Proposal::query()->firstOrFail();
    $seasonal = rtLine($template, $proposal, CollectionFrequency::PerSeason, attributes: ['schedule' => LineSchedule::SelectedMonths, 'schedule_months' => [3, 9]]);

    rtConfirm($actor, $template, [$seasonal->id]);

    expect($seasonal->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed);
});

test('a target with no library link cannot be confirmed', function () {
    $actor = mealManager();
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = rtFixture();
    $unlinked = rtLine($template, $proposal, linked: false);

    expect(rtRefusal(fn () => rtConfirm($actor, $template, [$unlinked->id])))->toBe(__('report_templates.link_library_first'))
        ->and($unlinked->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
});

test('new lines on a center past its template gate tell the owner the proposal and month range, with no activation', function () {
    $actor = mealManager();
    ['row' => $row, 'template' => $template, 'line' => $first] = rtFixture('active');
    Activity::withoutRecording(function () use ($template, $first): void {
        $template->forceFill(['status' => ReportTemplateStatus::Confirmed, 'confirmed_at' => '2026-10-01 09:00:00'])->save();
        $first->forceFill(['status' => ReportTemplateLineStatus::Confirmed, 'confirmed_at' => '2026-10-01 09:00:00'])->save();
    });
    $spring = Activity::withoutRecording(fn () => Proposal::factory()->create(['name' => 'Spring Hygiene', 'status' => ProposalStatus::Approved]));
    $newLine = rtLine($template, $spring, attributes: ['effective_from' => '2027-01-01', 'effective_to' => '2027-06-01']);
    $owner = userWithRole('Team Member', $row->responsible_employee_id);

    rtConfirm($actor, $template, [$newLine->id]);

    $activity = Activity::query()->where('event', 'report_template.lines_added')->sole();

    expect($newLine->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed)
        ->and($template->fresh()->confirmed_at->toDateTimeString())->toBe('2026-10-01 09:00:00')
        ->and($row->fresh()->isWaitingForTemplate())->toBeFalse()
        ->and($activity->properties['proposal_ids'])->toBe([$spring->id])
        ->and($activity->properties['from_month'])->toBe('2027-01')
        ->and($activity->properties['to_month'])->toBe('2027-06')
        ->and(sentencesFor($owner))->toContain($actor->name.' added indicators for “Spring Hygiene” to the report template of “'.$template->fresh()->program->name.'”, from January 2027 to June 2027');

});

test('a MEAL user who is not responsible for the project is refused', function () {
    holdMealManagerSlot();
    $outsider = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Rami'));
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    $this->actingAs($outsider);

    expect(fn () => app(ConfirmReportTemplate::class)->handle($template, [$line->id]))->toThrow(AuthorizationException::class);

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
});

test('the General Manager cannot confirm a report template', function () {
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    $this->actingAs(userWithRole('General Manager'));

    expect(fn () => app(ConfirmReportTemplate::class)->handle($template, [$line->id]))->toThrow(AuthorizationException::class);

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
});

test('the officer assigned to the place is forbidden, the MEAL Manager is allowed and the center passes its template gate', function () {
    holdMealManagerSlot();
    $officer = userWithRole('MEAL', insertHrEmployee(insertHrCity('Homs', 'حمص'), 'Nour', 'Ali'));
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    $template->forceFill(['center_id' => null, 'city_wide' => true])->save();
    ReportTemplateFiller::factory()->main()->create(['report_template_id' => $template->id]);
    // The row is the place now (Y-17), so it moves with the template.
    Activity::withoutRecording(function () use ($row): void {
        $row->centers()->delete();
        $row->forceFill(['city_wide' => true])->save();
    });
    $place = $template->place();
    DB::table('meal_coverages')->insert([
        'scope_type' => 'place',
        'scope_key' => 'place:'.$place->key(),
        'city_id' => $place->cityId,
        'program_id' => $place->programId,
        'city_wide' => true,
        'employee_id' => $officer->employee_id,
    ]);

    $this->actingAs($officer);
    expect(fn () => app(ConfirmReportTemplate::class)->handle($template, [$line->id]))->toThrow(AuthorizationException::class)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();

    rtConfirm(mealManager(), $template, [$line->id]);

    expect($row->fresh()->isWaitingForTemplate())->toBeFalse();
});

test('the MEAL Manager slot holder is allowed on a project another officer covers', function () {
    $manager = mealManager();
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    rtCoverRow($row, insertHrEmployee(firstNameEn: 'Nour'));

    rtConfirm($manager, $template, [$line->id]);

    expect($row->fresh()->isWaitingForTemplate())->toBeFalse();
});

test('confirming the same lines twice passes the gate once; the second call is stale', function () {
    $actor = mealManager();
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();

    rtConfirm($actor, $template, [$line->id]);

    $confirmedAt = $row->fresh()->template_confirmed_at;

    expect(rtRefusal(fn () => rtConfirm($actor, $template, [$line->id])))->toBe(__('report_templates.stale'))
        ->and($confirmedAt)->not->toBeNull()
        ->and($row->fresh()->template_confirmed_at)->toEqual($confirmedAt);
});

test('a line id from another template rejects the whole batch', function () {
    $actor = mealManager();
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    ['line' => $foreign] = rtFixture();

    expect(fn () => rtConfirm($actor, $template, [$line->id, $foreign->id]))->toThrow(ModelNotFoundException::class);

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($foreign->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
});

test('saving a line stores its schedule, collector, evidence and denominator', function () {
    $actor = mealManager();
    ['template' => $template, 'line' => $line] = rtFixture();
    $evidence = EvidenceType::factory()->create();
    $this->actingAs($actor);

    $saved = app(SaveReportTemplateLine::class)->handle($template, $line->id, rtLineInput($line, [
        'schedule' => 'selected_months',
        'schedule_months' => [9, 3, 9],
        'entered_by' => 'meal',
        'evidence_type_ids' => [$evidence->id],
        'fixed_denominator' => 250,
    ]));

    $fresh = $line->fresh();

    expect($saved->id)->toBe($line->id)
        ->and($fresh->schedule)->toBe(LineSchedule::SelectedMonths)
        ->and($fresh->schedule_months)->toBe([3, 9])
        ->and($fresh->once_after_months)->toBeNull()
        ->and($fresh->entered_by)->toBe(IndicatorCollector::Meal)
        ->and($fresh->fixed_denominator)->toBe(250)
        ->and($fresh->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($fresh->evidenceTypes()->pluck('evidence_types.id')->all())->toBe([$evidence->id]);
});

test('an invalid line is refused with a translated message', function (array $overrides, string $message) {
    $actor = mealManager();
    ['template' => $template, 'line' => $line] = rtFixture();
    $inactive = EvidenceType::factory()->create(['name_ar' => 'قديم']);
    $inactive->forceFill(['is_active' => false])->save();
    $this->actingAs($actor);

    $overrides = array_map(fn (mixed $value): mixed => $value === 'INACTIVE' ? [$inactive->id] : $value, $overrides);

    expect(rtRefusal(fn () => app(SaveReportTemplateLine::class)->handle($template, $line->id, rtLineInput($line, $overrides))))->toBe(__($message))
        ->and($line->fresh()->schedule)->toBe(LineSchedule::LibraryDefault);
})->with([
    'unknown schedule' => [['schedule' => 'weekly'], 'report_templates.schedule_invalid'],
    'selected months without months' => [['schedule' => 'selected_months', 'schedule_months' => []], 'report_templates.schedule_months_invalid'],
    'month 13' => [['schedule' => 'selected_months', 'schedule_months' => [13]], 'report_templates.schedule_months_invalid'],
    'once after zero months' => [['schedule' => 'once_after_months', 'once_after_months' => 0], 'report_templates.once_after_months_invalid'],
    'once after with no number' => [['schedule' => 'once_after_months', 'once_after_months' => null], 'report_templates.once_after_months_invalid'],
    'unknown collector' => [['entered_by' => 'donor'], 'report_templates.entered_by_invalid'],
    'inactive evidence type' => [['evidence_type_ids' => 'INACTIVE'], 'report_templates.evidence_types_invalid'],
    'zero denominator' => [['fixed_denominator' => 0], 'report_templates.fixed_denominator_invalid'],
]);

test('a confirmed seasonal line cannot go back to library_default', function () {
    $actor = mealManager();
    ['template' => $template, 'proposal' => $proposal] = rtFixture();
    $seasonal = rtLine($template, $proposal, CollectionFrequency::PerSeason, attributes: ['schedule' => LineSchedule::SelectedMonths, 'schedule_months' => [3]]);
    Activity::withoutRecording(fn () => $seasonal->forceFill(['status' => ReportTemplateLineStatus::Confirmed])->save());
    $this->actingAs($actor);

    expect(rtRefusal(fn () => app(SaveReportTemplateLine::class)->handle($template, $seasonal->id, rtLineInput($seasonal->fresh(), ['schedule' => 'library_default']))))
        ->toBe(__('report_templates.choose_measurement_months'));
});

test('saving a line changed since it was read, or a retired line, is stale', function (string $case) {
    $actor = mealManager();
    ['template' => $template, 'line' => $line] = rtFixture();
    $input = rtLineInput($line);

    if ($case === 'changed') {
        $input['expected_updated_at'] = '2026-10-14 09:00:00';
    } else {
        Activity::withoutRecording(fn () => $line->forceFill(['status' => ReportTemplateLineStatus::Retired])->save());
    }

    $this->actingAs($actor);

    expect(rtRefusal(fn () => app(SaveReportTemplateLine::class)->handle($template, $line->id, $input)))->toBe(__('report_templates.stale'))
        ->and($line->fresh()->schedule)->toBe(LineSchedule::LibraryDefault);
})->with(['changed', 'retired']);

test('saving a line of another template is not found, and a non-responsible user is refused', function () {
    $actor = mealManager();
    ['template' => $template] = rtFixture();
    ['line' => $foreign] = rtFixture();
    $this->actingAs($actor);

    expect(fn () => app(SaveReportTemplateLine::class)->handle($template, $foreign->id, rtLineInput($foreign)))->toThrow(ModelNotFoundException::class);

    $this->actingAs(userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Rami')));

    expect(fn () => app(SaveReportTemplateLine::class)->handle($template, $template->lines()->value('id'), rtLineInput($foreign)))->toThrow(AuthorizationException::class);
});

test('retiring a confirmed line stops it from the current month and keeps the row', function () {
    $actor = mealManager();
    ['template' => $template, 'line' => $line] = rtFixture();
    Activity::withoutRecording(fn () => $line->forceFill(['status' => ReportTemplateLineStatus::Confirmed])->save());
    $this->actingAs($actor);

    app(RetireReportTemplateLine::class)->handle($template, $line->id);

    $row = DB::table('report_template_lines')->find($line->id);

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('retired')
        ->and($row->effective_to)->toBe('2026-10-01');
});

test('only a confirmed line can be retired', function (ReportTemplateLineStatus $status) {
    $actor = mealManager();
    ['template' => $template, 'line' => $line] = rtFixture();
    Activity::withoutRecording(fn () => $line->forceFill(['status' => $status])->save());
    $this->actingAs($actor);

    expect(rtRefusal(fn () => app(RetireReportTemplateLine::class)->handle($template, $line->id)))->toBe(__('report_templates.stale'))
        ->and($line->fresh()->effective_to->toDateString())->toBe('2027-10-01');
})->with([
    'pending' => ReportTemplateLineStatus::Pending,
    'retired' => ReportTemplateLineStatus::Retired,
]);

test('retiring is refused to a non-responsible user and for another template\'s line', function () {
    $manager = mealManager();
    ['template' => $template, 'line' => $line] = rtFixture();
    ['line' => $foreign] = rtFixture();
    Activity::withoutRecording(fn () => $line->forceFill(['status' => ReportTemplateLineStatus::Confirmed])->save());

    $this->actingAs($manager);
    expect(fn () => app(RetireReportTemplateLine::class)->handle($template, $foreign->id))->toThrow(ModelNotFoundException::class);

    $this->actingAs(userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Rami')));
    expect(fn () => app(RetireReportTemplateLine::class)->handle($template, $line->id))->toThrow(AuthorizationException::class);

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed);
});

test('a center on an approved proposal says whose acceptance it waits for, or that it was declined', function () {
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture('draft');
    $assignment = $row->currentAssignment('responsible_employee_id');
    $name = HrEmployee::query()->find($row->responsible_employee_id, HrEmployee::NameColumns)->name;

    $assignment->forceFill(['status' => AssignmentStatus::Pending])->save();
    expect(rtRefusal(fn () => rtConfirm(mealManager(), $template, [$line->id])))
        ->toBe(__('report_templates.confirm_blocked.not_accepted', ['place' => $row->fresh()->label(), 'name' => $name]));

    $assignment->forceFill(['status' => AssignmentStatus::Rejected])->save();
    expect(rtRefusal(fn () => rtConfirm(mealManager(), $template, [$line->id])))
        ->toBe(__('report_templates.confirm_blocked.declined', ['place' => $row->fresh()->label(), 'name' => $name]))
        ->and($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending);
});

test('the template page says which place holds the confirmation back before anyone clicks', function () {
    ['row' => $row, 'template' => $template] = rtFixture('draft');
    $row->currentAssignment('responsible_employee_id')->forceFill(['status' => AssignmentStatus::Rejected])->save();
    $template->proposals()->syncWithoutDetaching([$row->proposal_id => ['joined_at' => now()]]);
    $manager = mealManager();

    $name = HrEmployee::query()->find($row->responsible_employee_id, HrEmployee::NameColumns)->name;
    $declined = __('report_templates.confirm_blocked.declined', ['place' => $row->fresh()->label(), 'name' => $name]);
    $reasons = collect(app(ConfirmReportTemplate::class)->blockingPlaces($template));

    expect($reasons->pluck('reason'))->toContain($declined)
        ->and($reasons->firstWhere('reason', $declined)['proposal']->id)->toBe($row->proposal_id);

    Livewire::actingAs($manager)->test('pages::report-templates.show', ['reportTemplate' => $template])
        ->assertSeeHtml('data-test="template-confirm-blockers"')
        ->assertSee($declined);
});

test('the MEAL Manager reminds a responsible who has not accepted the place yet, once a day', function () {
    ['row' => $row, 'template' => $template] = rtFixture('draft');
    $row->currentAssignment('responsible_employee_id')->forceFill(['status' => AssignmentStatus::Pending])->save();
    $template->proposals()->syncWithoutDetaching([$row->proposal_id => ['joined_at' => now()]]);
    $responsible = userWithRole('Team Member', $row->responsible_employee_id);
    $manager = mealManager();

    $page = Livewire::actingAs($manager)->test('pages::report-templates.show', ['reportTemplate' => $template])
        ->assertSeeHtml('data-test="remind-place-responsible-'.$row->id.'"')
        ->call('remindPlaceResponsible', $row->id);

    expect(UserNotification::query()->forUser($responsible)->count())->toBe(1);

    $page->call('remindPlaceResponsible', $row->id);

    expect(UserNotification::query()->forUser($responsible)->count())->toBe(1);
});

test('the responsible accepts the place from the template and the proposal page, and the place no longer blocks the template', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template] = rtFixture('draft');
    $row->currentAssignment('responsible_employee_id')->forceFill(['status' => AssignmentStatus::Pending])->save();
    $template->proposals()->syncWithoutDetaching([$row->proposal_id => ['joined_at' => now()]]);
    $responsible = userWithRole('Managers', $row->responsible_employee_id);

    Livewire::actingAs($responsible)->test('pages::proposals.show', ['proposal' => $proposal])
        ->assertSeeHtml('data-test="accept-place-'.$row->id.'"')
        ->assertSeeHtml('data-test="decline-place-'.$row->id.'"');

    Livewire::actingAs(mealManager())->test('pages::report-templates.show', ['reportTemplate' => $template])
        ->assertDontSeeHtml('data-test="accept-place-'.$row->id.'"');

    Livewire::actingAs($responsible)->test('pages::report-templates.show', ['reportTemplate' => $template])
        ->assertSeeHtml('data-test="place-assignment-ask"')
        ->call('acceptPlaceAssignment', $row->id)
        ->assertDontSeeHtml('data-test="accept-place-'.$row->id.'"');

    $stillBlocking = collect(app(ConfirmReportTemplate::class)->blockingPlaces($template->fresh()))->map(fn (array $blocker): int => $blocker['row']->id);

    expect($row->fresh()->state())->toBe(LocationState::WaitingForTemplate)
        ->and($stillBlocking)->not->toContain($row->id);
});

test('a place whose responsible has no request on record can still be accepted', function () {
    ['row' => $row, 'template' => $template] = rtFixture('draft');
    $row->assignments()->delete();
    $template->proposals()->syncWithoutDetaching([$row->proposal_id => ['joined_at' => now()]]);
    $responsible = userWithRole('Managers', $row->responsible_employee_id);

    Livewire::actingAs($responsible)->test('pages::report-templates.show', ['reportTemplate' => $template])
        ->assertSeeHtml('data-test="accept-place-'.$row->id.'"')
        ->assertDontSeeHtml('data-test="decline-place-'.$row->id.'"')
        ->call('acceptPlaceAssignment', $row->id)
        ->assertDontSeeHtml('data-test="accept-place-'.$row->id.'"');

    expect($row->fresh()->isAssignmentAcknowledged('responsible_employee_id'))->toBeTrue()
        ->and($row->fresh()->state())->toBe(LocationState::WaitingForTemplate);
});

test('changing the program of a place keeps the acceptance its responsible already gave', function () {
    $proposal = Proposal::factory()->create();
    $employeeId = insertHrEmployee();
    $first = Program::factory()->create();
    $second = Program::factory()->create();
    $cityId = insertHrCity('Aleppo');
    $rows = app(ProposalLocationRows::class);

    $rows->replace($proposal, [['city_id' => $cityId, 'program_id' => $first->id, 'responsible_employee_id' => $employeeId, 'center_ids' => [], 'is_new' => true, 'city_wide' => true]]);
    $old = $proposal->locations()->sole();
    $old->currentAssignment('responsible_employee_id')->forceFill(['status' => AssignmentStatus::Acknowledged, 'responded_at' => now()])->save();

    $rows->replace($proposal, [['city_id' => $cityId, 'program_id' => $second->id, 'responsible_employee_id' => $employeeId, 'center_ids' => [], 'is_new' => true, 'city_wide' => true]]);
    $rebuilt = $proposal->locations()->sole();

    expect($rebuilt->id)->not->toBe($old->id)
        ->and($rebuilt->isAssignmentAcknowledged('responsible_employee_id'))->toBeTrue();
});

test('a stopped center refuses the confirmation and says so, while its row\'s other center would not', function () {
    ['row' => $row, 'template' => $template, 'line' => $line] = rtFixture();
    Activity::withoutRecording(fn () => $row->centers()->create(['center_id' => insertHrCenter((int) $row->city_id, 'Second '.Str::random(4))]));
    $row->centers()->where('center_id', $template->center_id)->update(['stopped_on' => '2026-10-01', 'stopped_reason' => 'Closed by HR']);

    expect($row->fresh()->hasStopped())->toBeFalse()
        ->and(rtRefusal(fn () => rtConfirm(mealManager(), $template, [$line->id])))
        ->toBe(__('report_templates.confirm_blocked.status', ['place' => $row->fresh()->label(), 'status' => LocationState::Stopped->label()]))
        ->and($line->fresh()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
});

test('a center whose proposal is not funded refuses the confirmation', function () {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template, 'line' => $line] = rtFixture();
    Activity::withoutRecording(fn () => $proposal->forceFill(['status' => ProposalStatus::Submitted])->save());

    expect(rtRefusal(fn () => rtConfirm(mealManager(), $template, [$line->id])))
        ->toBe(__('report_templates.confirm_blocked.status', ['place' => $row->fresh()->label(), 'status' => LocationState::NotFunded->label()]))
        ->and($row->fresh()->isWaitingForTemplate())->toBeTrue();
});

test('the proposal goes active only once every open center has its template, and a stopped center holds nothing back', function (bool $otherStopped, ProposalStatus $expected) {
    ['row' => $row, 'proposal' => $proposal, 'template' => $template, 'line' => $line] = rtFixture();
    $other = ProposalLocation::factory()->approved()->withCenters()->create(['proposal_id' => $proposal->id]);

    if ($otherStopped) {
        $other->centers()->update(['stopped_on' => '2026-10-01', 'stopped_reason' => 'Closed by HR']);
    }

    rtConfirm(mealManager(), $template, [$line->id]);

    expect($row->fresh()->isWaitingForTemplate())->toBeFalse()
        ->and($other->fresh()->isWaitingForTemplate())->toBeTrue()
        ->and($proposal->fresh()->status)->toBe($expected)
        ->and(DB::table('proposal_status_notes')->where('proposal_id', $proposal->id)->where('status', ProposalStatus::Active->value)->count())
        ->toBe($expected === ProposalStatus::Active ? 1 : 0);
})->with([
    'another center still waits' => [false, ProposalStatus::Approved],
    'the other center is stopped' => [true, ProposalStatus::Active],
]);
