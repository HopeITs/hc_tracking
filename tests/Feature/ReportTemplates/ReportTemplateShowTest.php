<?php

use App\Enums\AssignmentStatus;
use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Enums\ReportTemplateStatus;
use App\Events\ReportTemplateConfirmed;
use App\Models\Activity;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateChangeRequest;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Models\User;
use App\Notifications\ActivityPresenter;
use App\Notifications\Recipients\ReportTemplateRecipients;
use App\Support\MonthlyReportLineBuilder;
use App\Support\Reporting\TemplateDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The report template's own page, Build tab (Task 1.4): header facts, lines
| and narrative questions, edited by the MEAL Manager only, read-only for
| everyone else who may see it. A change to a confirmed template tells the
| people of its place (report_template.changed).
*/

beforeEach(fn () => $this->travelTo('2026-10-14 10:00:00'));

/**
 * A template at a city, program and center of its own, whose one proposal
 * names a responsible employee, and a program manager.
 *
 * @return array{template: ReportTemplate, proposal: Proposal, cityId: int, centerId: int, program: Program, responsible: int, programManager: int}
 */
function rtsTemplate(bool $confirmed = false): array
{
    $cityId = insertHrCity('Aleppo', 'حلب');
    $centerId = insertHrCenter($cityId, 'Hope Center Aleppo', 'مركز الأمل');
    $responsible = insertHrEmployee($cityId, 'Cora', 'Center');
    $programManager = insertHrEmployee(null, 'Pam', 'Programmer');
    $program = Program::factory()->create(['name_en' => 'Education', 'name_ar' => 'التعليم', 'manager_id' => $programManager]);

    $template = Activity::withoutRecording(function () use ($cityId, $centerId, $program, $responsible, $confirmed): ReportTemplate {
        $template = ReportTemplate::factory()
            ->when($confirmed, fn ($factory) => $factory->confirmed())
            ->create(['city_id' => $cityId, 'program_id' => $program->id, 'center_id' => $centerId]);
        ProposalLocation::query()->whereIn('proposal_id', $template->proposals()->pluck('proposals.id'))->update(['responsible_employee_id' => $responsible, 'template_confirmed_at' => '2026-01-01 00:00:00']);

        return $template;
    });

    return [
        'template' => $template, 'proposal' => $template->proposals()->firstOrFail(), 'cityId' => $cityId, 'centerId' => $centerId,
        'program' => $program, 'responsible' => $responsible, 'programManager' => $programManager,
    ];
}

/**
 * A library-linked line for a new target of the proposal.
 *
 * @param  array<string, mixed>  $attributes
 */
function rtsLine(ReportTemplate $template, Proposal $proposal, bool $confirmed = false, array $attributes = []): ReportTemplateLine
{
    return Activity::withoutRecording(function () use ($template, $proposal, $confirmed, $attributes): ReportTemplateLine {
        $indicator = Indicator::factory()->create(['library_indicator_id' => LibraryIndicator::factory()->create()->id]);
        $target = PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id]);

        return ReportTemplateLine::factory()
            ->when($confirmed, fn ($factory) => $factory->confirmed())
            ->create([
                'report_template_id' => $template->id,
                'plan_indicator_id' => $target->id,
                'effective_from' => '2026-11-01',
                'effective_to' => '2027-10-01',
                ...$attributes,
            ]);
    });
}

function rtsPage(User $user, ReportTemplate $template): Testable
{
    return Livewire::actingAs($user)->test('pages::report-templates.show', ['reportTemplate' => $template]);
}

function rtsChangedCount(): int
{
    return Activity::query()->where('event', 'report_template.changed')->count();
}

/**
 * A month of the template, built by MonthlyReportLineBuilder as the daily
 * prepare or Refresh does.
 */
function rtsBuiltMonth(ReportTemplate $template, string $period, MonthlyReportStatus $status = MonthlyReportStatus::Draft): MonthlyReport
{
    $report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $template->id, 'period' => $period]));
    app(MonthlyReportLineBuilder::class)->build($report);

    if ($status !== MonthlyReportStatus::Draft) {
        Activity::withoutRecording(fn () => $report->forceFill(['status' => $status, 'submitted_at' => now()])->save());
    }

    return $report->fresh();
}

test('the header names the place, program manager, fillers and MEAL officer', function () {
    $made = rtsTemplate();
    $managerEmployee = holdMealManagerSlot();
    $filler = userWithRole('Managers', $made['responsible']);
    $officerEmployee = insertHrEmployee($made['cityId'], 'Olga', 'Officer');
    userWithRole('MEAL', $officerEmployee);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($made['cityId'])->create(['employee_id' => $officerEmployee]));

    rtsPage(userWithRole('MEAL', $managerEmployee), $made['template'])
        ->assertSee('Aleppo')
        ->assertSee('Education')
        ->assertSee('Pam Programmer')
        ->assertSee('Hope Center Aleppo')
        ->assertSee($filler->name)
        ->assertSee('Olga Officer')
        ->assertSeeHtml('id="details"')
        ->assertSeeHtml('id="lines"')
        ->assertSeeHtml('id="questions"');
});

test('every build section starts collapsed, the talk thread too while no request is open', function () {
    $made = rtsTemplate();

    $html = rtsPage(mealManager(), $made['template'])->html();

    preg_match_all('/<details\b[^>]*>/', $html, $folds);

    expect($folds[0])->toHaveCount(8)
        ->and(array_filter($folds[0], fn (string $tag): bool => preg_match('/\sopen[\s>]/', $tag) === 1))->toBe([]);
});

test('the calendar link opens the proposal page at its activity calendar', function () {
    $made = rtsTemplate();

    rtsPage(mealManager(), $made['template'])
        ->assertSeeHtml('href="'.e(route('proposals.show', $made['proposal']).'#activity-calendar').'"');
});

test('a field work template reads "Field work, no center"', function () {
    $made = rtsTemplate();
    $made['template']->forceFill(['city_wide' => true, 'center_id' => null])->save();

    rtsPage(mealManager(), $made['template']->fresh())->assertSee('Field work, no center');
});

test('the MEAL Manager sees the pending banner, the sticky confirm bar and the people to be told', function () {
    $made = rtsTemplate();
    rtsLine($made['template'], $made['proposal']);
    $filler = userWithRole('Managers', $made['responsible']);

    rtsPage(mealManager(), $made['template'])
        ->assertSeeHtml('data-test="template-pending-banner"')
        ->assertSeeHtml('data-test="template-confirm-bar"')
        ->assertSeeHtml('data-test="template-confirm-button"')
        ->call('selectAllPendingTemplateLines')
        ->call('askConfirmReportTemplate')
        ->assertSet('showTemplateConfirmModal', true)
        ->assertSee($filler->name);
});

test('the MEAL Manager confirms the selected pending lines', function () {
    Event::fake([ReportTemplateConfirmed::class]);
    $made = rtsTemplate();
    $line = rtsLine($made['template'], $made['proposal']);
    // A template is confirmed for a funded center whose responsible accepted it.
    Activity::withoutRecording(function () use ($made): void {
        $made['proposal']->forceFill(['status' => ProposalStatus::Approved, 'actual_date_begin' => '2026-01-01'])->save();
        ProposalLocation::query()->where('proposal_id', $made['proposal']->id)->firstOrFail()->assignments()->create([
            'field' => 'responsible_employee_id', 'employee_id' => $made['responsible'], 'status' => AssignmentStatus::Acknowledged, 'responded_at' => now(),
        ]);
    });

    rtsPage(mealManager(), $made['template'])
        ->set('selectedTemplateLineIds', [(string) $line->id])
        ->call('confirmReportTemplate')
        ->assertSet('showTemplateConfirmModal', false);

    expect($made['template']->fresh()->status)->toBe(ReportTemplateStatus::Confirmed)
        ->and($line->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed);
    Event::assertDispatched(ReportTemplateConfirmed::class);
});

test('editing a line schedule on a confirmed template saves it and sends one change notice', function () {
    $made = rtsTemplate(confirmed: true);
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true);

    rtsPage(mealManager(), $made['template'])
        ->call('openTemplateLineModal', $line->id)
        ->assertSet('showTemplateLineModal', true)
        ->set('templateLineSchedule', 'selected_months')
        ->set('templateLineMonths', ['3', '6'])
        ->call('saveTemplateLine')
        ->assertSet('showTemplateLineModal', false);

    expect($line->fresh()->schedule_months)->toEqual([3, 6])
        ->and(rtsChangedCount())->toBe(1);
});

test('an edit of a confirmed line reaches its drafts at once, as the edit dialog says, and a submitted report keeps its own', function () {
    $this->travelTo('2026-12-02 10:00:00');
    $made = rtsTemplate(confirmed: true);
    $made['proposal']->forceFill(['planned_date_begin' => '2026-01-10', 'planned_date_end' => '2027-12-31', 'actual_date_begin' => '2026-01-10', 'actual_date_end' => '2027-12-31'])->save();
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true, attributes: ['schedule' => 'monthly', 'entered_by' => IndicatorCollector::ProjectTeam, 'fixed_denominator' => 100]);
    $submitted = rtsBuiltMonth($made['template'], '2026-11-01', MonthlyReportStatus::Submitted);
    $draft = rtsBuiltMonth($made['template'], '2026-12-01');

    rtsPage(mealManager(), $made['template'])
        ->call('openTemplateLineModal', $line->id)
        ->set('templateLineEnteredBy', IndicatorCollector::Meal->value)
        ->set('templateLineFixedDenominator', '250')
        ->call('saveTemplateLine')
        ->assertHasNoErrors();

    expect($draft->lines()->sole()->entered_by)->toBe(IndicatorCollector::Meal)
        ->and($draft->lines()->sole()->fixed_denominator)->toBe(250)
        ->and($submitted->lines()->sole()->entered_by)->toBe(IndicatorCollector::ProjectTeam)
        ->and($submitted->lines()->sole()->fixed_denominator)->toBe(100);
});

test('editing a line of a template still pending sends no change notice', function () {
    $made = rtsTemplate();
    $line = rtsLine($made['template'], $made['proposal']);

    rtsPage(mealManager(), $made['template'])
        ->call('openTemplateLineModal', $line->id)
        ->set('templateLineSchedule', 'selected_months')
        ->set('templateLineMonths', ['3'])
        ->call('saveTemplateLine');

    expect($line->fresh()->schedule_months)->toEqual([3])
        ->and(rtsChangedCount())->toBe(0);
});

test('retiring a confirmed line stops it and sends one change notice', function () {
    $made = rtsTemplate(confirmed: true);
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true);

    rtsPage(mealManager(), $made['template'])
        ->call('askRetireTemplateLine', $line->id)
        ->assertSet('showRetireTemplateLineModal', true)
        ->call('retireTemplateLine')
        ->assertSet('showRetireTemplateLineModal', false);

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Retired)
        ->and(rtsChangedCount())->toBe(1);
});

test('a line retired on the page is still due in its retire month, as the retire dialog says, and not after', function () {
    $this->travelTo('2026-12-02 10:00:00');
    $made = rtsTemplate(confirmed: true);
    $made['proposal']->forceFill(['planned_date_begin' => '2026-01-10', 'planned_date_end' => '2027-12-31', 'actual_date_begin' => '2026-01-10', 'actual_date_end' => '2027-12-31'])->save();
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true, attributes: ['schedule' => 'monthly']);

    rtsPage(mealManager(), $made['template'])
        ->call('askRetireTemplateLine', $line->id)
        ->call('retireTemplateLine');

    $line = $line->fresh()->load('planIndicator.indicator.libraryIndicator');

    expect($line->effective_to->toDateString())->toBe('2026-12-01')
        ->and($line->isDueIn(CarbonImmutable::parse('2026-12-01')))->toBeTrue()
        ->and($line->isDueIn(CarbonImmutable::parse('2027-01-01')))->toBeFalse()
        ->and(rtsBuiltMonth($made['template'], '2026-12-01')->lines()->count())->toBe(1)
        ->and(rtsBuiltMonth($made['template'], '2027-01-01')->lines()->count())->toBe(0);
});

test('a retired line is brought back after a confirm: it restarts this month, to its proposal\'s end, with one change notice', function () {
    $made = rtsTemplate(confirmed: true);
    $made['proposal']->forceFill(['planned_date_begin' => '2026-01-10', 'planned_date_end' => '2027-06-30', 'actual_date_begin' => null, 'actual_date_end' => null])->save();
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true, attributes: ['schedule' => 'monthly']);

    rtsPage(mealManager(), $made['template'])
        ->call('askRetireTemplateLine', $line->id)
        ->call('retireTemplateLine');
    $this->travelTo('2026-12-03 10:00:00');
    $gapMonth = rtsBuiltMonth($made['template'], '2026-11-01');
    $thisMonth = rtsBuiltMonth($made['template'], '2026-12-01');

    expect($gapMonth->lines()->count())->toBe(0)
        ->and($thisMonth->lines()->count())->toBe(0);

    rtsPage(mealManager(), $made['template'])
        ->assertSeeHtml('data-test="template-bring-back-line-'.$line->id.'"')
        ->call('askBringBackTemplateLine', $line->id)
        ->assertSet('showBringBackTemplateLineModal', true)
        ->assertSee(__('report_templates.tab.bring_back_title'))
        ->call('bringBackTemplateLine')
        ->assertSet('showBringBackTemplateLineModal', false);

    $line = $line->fresh();

    expect($line->status)->toBe(ReportTemplateLineStatus::Confirmed)
        ->and($line->effective_from->toDateString())->toBe('2026-12-01')
        ->and($line->effective_to->toDateString())->toBe('2027-06-01')
        ->and($line->isDueIn(CarbonImmutable::parse('2026-12-01')))->toBeTrue()
        ->and($line->isDueIn(CarbonImmutable::parse('2026-11-01')))->toBeFalse()
        ->and($thisMonth->lines()->count())->toBe(1)
        ->and(rtsChangedCount())->toBe(2)
        ->and(Activity::query()->where('event', 'report_template.changed')->latest('id')->first()->properties['change'])->toBe('line_brought_back');

    app(MonthlyReportLineBuilder::class)->build($gapMonth->fresh());

    expect($gapMonth->lines()->count())->toBe(0);
});

test('a line retired and brought back in the same month keeps its start, as no month was skipped', function () {
    $made = rtsTemplate(confirmed: true);
    $made['proposal']->forceFill(['planned_date_begin' => '2026-01-10', 'planned_date_end' => '2027-06-30', 'actual_date_begin' => null, 'actual_date_end' => null])->save();
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true, attributes: ['schedule' => 'monthly']);

    rtsPage(mealManager(), $made['template'])
        ->call('askRetireTemplateLine', $line->id)
        ->call('retireTemplateLine')
        ->call('askBringBackTemplateLine', $line->id)
        ->call('bringBackTemplateLine');

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed)
        ->and($line->fresh()->effective_from->toDateString())->toBe('2026-11-01')
        ->and($line->fresh()->effective_to->toDateString())->toBe('2027-06-01');
});

test('only a retired line with months left comes back', function () {
    $made = rtsTemplate(confirmed: true);
    $made['proposal']->forceFill(['planned_date_begin' => '2025-01-10', 'planned_date_end' => '2026-09-30', 'actual_date_begin' => null, 'actual_date_end' => null])->save();
    $confirmed = rtsLine($made['template'], $made['proposal'], confirmed: true);
    $ended = rtsLine($made['template'], $made['proposal'], attributes: ['status' => ReportTemplateLineStatus::Retired, 'effective_to' => '2026-08-01']);

    rtsPage(mealManager(), $made['template'])
        ->assertDontSeeHtml('data-test="template-bring-back-line-'.$confirmed->id.'"')
        ->call('askBringBackTemplateLine', $confirmed->id)
        ->call('bringBackTemplateLine')
        ->call('askBringBackTemplateLine', $ended->id)
        ->call('bringBackTemplateLine');

    expect($confirmed->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed)
        ->and($ended->fresh()->status)->toBe(ReportTemplateLineStatus::Retired)
        ->and($ended->fresh()->effective_to->toDateString())->toBe('2026-08-01')
        ->and(rtsChangedCount())->toBe(0);
});

test('saving a line or a question without changing it tells nobody', function () {
    $made = rtsTemplate(confirmed: true);
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true);
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id]);

    rtsPage(mealManager(), $made['template'])
        ->call('openTemplateLineModal', $line->id)
        ->call('saveTemplateLine')
        ->assertHasNoErrors()
        ->call('openEditTemplateQuestion', $question->id)
        ->call('saveTemplateQuestion')
        ->assertHasNoErrors();

    expect(rtsChangedCount())->toBe(0);
});

test('a line or a question edited in another tab within the same second is stale, not overwritten', function () {
    $made = rtsTemplate(confirmed: true);
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true);
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id, 'text_ar' => 'نص أول']);
    $manager = mealManager();

    $first = rtsPage($manager, $made['template'])->call('openTemplateLineModal', $line->id);
    rtsPage($manager, $made['template'])->call('openTemplateLineModal', $line->id)->set('templateLineEnteredBy', 'meal')->call('saveTemplateLine');
    $first->set('templateLineFixedDenominator', '40')->call('saveTemplateLine');

    expect($line->fresh()->entered_by->value)->toBe('meal')
        ->and($line->fresh()->fixed_denominator)->toBeNull();

    $first = rtsPage($manager, $made['template'])->call('openEditTemplateQuestion', $question->id);
    rtsPage($manager, $made['template'])->call('openEditTemplateQuestion', $question->id)->set('templateQuestionTextAr', 'نص ثان')->call('saveTemplateQuestion');
    $first->set('templateQuestionTextEn', 'Overwrite')->call('saveTemplateQuestion');

    expect($question->fresh()->text_ar)->toBe('نص ثان')
        ->and($question->fresh()->text_en)->not->toBe('Overwrite');
});

test('the MEAL Manager adds, moves and switches questions off and on', function () {
    $made = rtsTemplate(confirmed: true);
    $first = ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id, 'frequency' => NarrativeQuestionFrequency::Monthly]);
    $second = ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id, 'frequency' => NarrativeQuestionFrequency::Monthly]);

    $page = rtsPage(mealManager(), $made['template'])
        ->call('openAddTemplateQuestion')
        ->assertSet('showTemplateQuestionModal', true)
        ->set('templateQuestionTextAr', 'ما الذي تغير؟')
        ->set('templateQuestionTextEn', 'What changed?')
        ->set('templateQuestionFrequency', NarrativeQuestionFrequency::Monthly->value)
        ->call('saveTemplateQuestion')
        ->assertSet('showTemplateQuestionModal', false);

    expect($made['template']->questions()->where('text_en', 'What changed?')->exists())->toBeTrue()
        ->and(rtsChangedCount())->toBe(1);

    $page->call('moveTemplateQuestion', $second->id, 'up');
    expect(rtsChangedCount())->toBe(1);

    $page->call('askSwitchOffTemplateQuestion', $first->id)->call('switchOffTemplateQuestion');
    expect($first->fresh()->is_active)->toBeFalse()
        ->and(rtsChangedCount())->toBe(2);

    $page->call('switchOnTemplateQuestion', $first->id);
    expect($first->fresh()->is_active)->toBeTrue()
        ->and(rtsChangedCount())->toBe(3);
});

test('an unanswered question is deleted, an answered one is not', function () {
    $made = rtsTemplate(confirmed: true);
    $unanswered = ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id]);
    $answered = ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id]);
    MonthlyReportAnswer::factory()->create(['report_template_question_id' => $answered->id]);

    $page = rtsPage(mealManager(), $made['template'])
        ->call('askDeleteTemplateQuestion', $unanswered->id)
        ->call('deleteTemplateQuestion');

    expect($made['template']->questions()->whereKey($unanswered->id)->exists())->toBeFalse()
        ->and(rtsChangedCount())->toBe(1);

    $page->call('askDeleteTemplateQuestion', $answered->id)
        ->assertSet('deletingTemplateQuestionHasAnswers', true)
        ->call('deleteTemplateQuestion');

    expect($made['template']->questions()->whereKey($answered->id)->exists())->toBeTrue()
        ->and(rtsChangedCount())->toBe(1);
});

test('the change notice goes to the people of the place and reads in both languages', function () {
    $made = rtsTemplate(confirmed: true);
    $filler = userWithRole('Managers', $made['responsible']);
    $manager = userWithRole('Managers', $made['programManager']);
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true);

    rtsPage(mealManager(), $made['template'])
        ->call('askRetireTemplateLine', $line->id)
        ->call('retireTemplateLine');

    $activity = Activity::query()->where('event', 'report_template.changed')->firstOrFail();
    $recipients = app(ReportTemplateRecipients::class)->directUserIds($activity);

    expect($recipients)->toContain($filler->id, $manager->id)
        ->and($recipients)->toEqualCanonicalizing(TemplateDirectory::notifiablesOf($made['template'])->modelKeys());

    foreach (['en' => 'a line was retired', 'ar' => 'أُوقف بند'] as $locale => $change) {
        $sentence = app(ActivityPresenter::class)->sentence($activity, $locale);

        expect($sentence)->toContain($change)->not->toMatch('/:[a-z_]{2,}/')->not->toStartWith('notifications.');
    }
});

test('a MEAL officer reads the page with no controls and cannot confirm', function () {
    holdMealManagerSlot();
    $made = rtsTemplate();
    $line = rtsLine($made['template'], $made['proposal']);
    $officer = userWithRole('MEAL', insertHrEmployee());
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($made['cityId'])->create(['employee_id' => $officer->employee_id]));

    rtsPage($officer, $made['template'])
        ->assertOk()
        ->assertSee('Only the MEAL Manager sets up this template. Everyone else fills their own part of the report.')
        ->assertDontSeeHtml('data-test="template-confirm-button"')
        ->assertDontSeeHtml('data-test="template-edit-line-'.$line->id.'"')
        ->assertDontSeeHtml('data-test="template-add-question"')
        ->set('selectedTemplateLineIds', [(string) $line->id])
        ->call('confirmReportTemplate')
        ->assertForbidden();

    expect($made['template']->fresh()->status)->toBe(ReportTemplateStatus::Pending);
});

test('nobody but the MEAL Manager can call any write method of the page', function (string $role) {
    $made = rtsTemplate(confirmed: true);
    holdMealManagerSlot();
    $line = rtsLine($made['template'], $made['proposal'], confirmed: true);
    $retired = rtsLine($made['template'], $made['proposal'], attributes: ['status' => ReportTemplateLineStatus::Retired]);
    $centerManager = userWithRole('Managers', $made['responsible']);
    [$question, $field, $request] = Activity::withoutRecording(fn (): array => [
        ReportTemplateQuestion::factory()->create(['report_template_id' => $made['template']->id]),
        ReportTemplateField::factory()->create(['report_template_id' => $made['template']->id]),
        ReportTemplateChangeRequest::factory()->create(['report_template_id' => $made['template']->id, 'requested_by' => $centerManager->id]),
    ]);
    $user = match ($role) {
        'center manager' => $centerManager,
        'program manager' => userWithRole('Managers', $made['programManager']),
        default => (function () use ($made): User {
            $officer = userWithRole('MEAL', insertHrEmployee());
            Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($made['cityId'])->create(['employee_id' => $officer->employee_id]));

            return $officer;
        })(),
    };
    $calls = [
        ['editTemplateSection', ['beneficiaries']], ['askSaveTemplateSection', []], ['confirmTemplateSave', []],
        ['askSaveTemplateField', []], ['askRemoveTemplateField', [$field->id]], ['moveTemplateField', [$field->id, 'down']],
        ['editTemplateField', [$field->id]], ['addTemplateFileKind', []], ['addAgeGroup', []],
        ['selectAllPendingTemplateLines', []], ['askConfirmReportTemplate', []], ['confirmReportTemplate', []],
        ['openTemplateLineModal', [$line->id]], ['saveTemplateLine', []], ['askRetireTemplateLine', [$line->id]],
        ['retireTemplateLine', []], ['askBringBackTemplateLine', [$retired->id]], ['bringBackTemplateLine', []],
        ['remindPlaceResponsible', [1]], ['openAddTemplateQuestion', []],
        ['openEditTemplateQuestion', [$question->id]], ['saveTemplateQuestion', []], ['moveTemplateQuestion', [$question->id, 'down']],
        ['askSwitchOffTemplateQuestion', [$question->id]], ['switchOnTemplateQuestion', [$question->id]],
        ['askDeleteTemplateQuestion', [$question->id]], ['markChangeDone', [$request->id]], ['declineChange', [$request->id]],
    ];

    foreach ($calls as [$method, $arguments]) {
        rtsPage($user, $made['template'])->call($method, ...$arguments)->assertForbidden();
    }

    expect($line->fresh()->status)->toBe(ReportTemplateLineStatus::Confirmed)
        ->and($retired->fresh()->status)->toBe(ReportTemplateLineStatus::Retired)
        ->and($request->fresh()->isOpen())->toBeTrue();
})->with(['center manager', 'program manager', 'covering MEAL officer']);

test('a user outside the places they may see is refused by URL', function () {
    holdMealManagerSlot();
    $made = rtsTemplate();
    $stranger = userWithRole('MEAL', insertHrEmployee());

    $this->actingAs($stranger)->get(route('report-templates.show', $made['template']))->assertForbidden();
});
