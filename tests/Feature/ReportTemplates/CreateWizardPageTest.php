<?php

use App\Actions\ReportTemplates\CreateReportTemplateForProposal;
use App\Enums\IndicatorMeasure;
use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\NarrativeQuestion;
use App\Models\PlanIndicator;
use App\Models\ProgramTemplate;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplatePlacement;
use App\Models\Result;
use App\Support\Reporting\PlaceBridge;
use App\Support\ReportTemplatePrefiller;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| The New report template wizard (Report Template Builder, Task 1.5): four
| steps (proposal, place, report, indicators with "Start from"; a free place
| skips the report step), MEAL Manager only. A free place starts a template; an occupied place is
| joined or made separate, which is how a waiting reporting choice is decided.
*/

/**
 * The fixture's first proposal with a second target of another library
 * indicator, and the key of its place.
 *
 * @return array{fixture: array<string, mixed>, placeKey: string, extraLibrary: LibraryIndicator, extraTargetId: int}
 */
function wizardFixture(): array
{
    $fixture = placementFixture();
    $extra = LibraryIndicator::factory()->create(['frequency' => 'monthly', 'collected_by' => 'project_team', 'measure' => 'numeric', 'denominator_basis' => null]);
    $extraTarget = donorReportTarget($fixture['proposals'][0], $fixture['row'], $extra);
    $place = collect(app(PlaceBridge::class)->placesOfProposal($fixture['proposals'][0]))->first();

    return ['fixture' => $fixture, 'placeKey' => $place->key(), 'extraLibrary' => $extra, 'extraTargetId' => $extraTarget->id];
}

/**
 * Two proposals at one place, the second waiting for a reporting choice.
 *
 * @return array{fixture: array<string, mixed>, placement: ReportTemplatePlacement, template: ReportTemplate}
 */
function wizardOccupied(): array
{
    $fixture = placementFixture();
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillForProposal($fixture['proposals'][0]);
    $prefiller->prefillForProposal($fixture['proposals'][1]);

    return [
        'fixture' => $fixture,
        'placement' => ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->sole(),
        'template' => ReportTemplate::query()->sole(),
    ];
}

test('only the MEAL Manager opens the wizard or acts in it', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $officer = userWithRole('MEAL', insertHrEmployee());

    $this->actingAs($officer)->get(route('report-templates.create'))->assertForbidden();
    Livewire::actingAs($officer)->test('pages::report-templates.create')->assertForbidden();
    $this->actingAs(mealManager())->get(route('report-templates.create'))->assertOk()->assertSee(__('report_template_wizard.steps.proposal'));
    expect(ReportTemplate::query()->count())->toBe(0);
});

test('the first step lists the donor-approved proposals and skips the way at a free place', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();

    Livewire::actingAs(mealManager())->test('pages::report-templates.create')
        ->assertSet('step', 1)
        ->assertSee('First grant')
        ->assertSeeHtml('data-test="wizard-proposal-search"')
        ->assertSeeHtml('data-search="'.e(mb_strtolower($fixture['proposals'][0]->name.' '.$fixture['proposals'][0]->internal_project_number)).'"')
        ->set('proposalId', (string) $fixture['proposals'][0]->id)
        ->call('chooseProposal')->assertSet('step', 2)
        ->assertSeeHtml('data-place-option="'.$placeKey.'"')
        ->assertSet('placeKey', $placeKey)
        ->call('choosePlace')->assertSet('step', 4)->assertSet('way', 'new')
        ->assertSeeHtml('data-test="start-from-none"')
        ->assertSee(__('report_template_wizard.picked.new'))
        ->call('goToStep', 3)->assertSet('step', 2);
});

test('step 4 ticks every indicator or none, and shows how many are ticked', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $logframe = wizardLogframeIndicator($fixture);

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('programTemplateId', '')
        ->call('tickNoIndicators')
        ->assertSet('selectedPlacementTargets', [])->assertSet('selectedIndicators', [])
        ->assertSee(__('report_template_wizard.indicators.ticked', ['count' => 0, 'total' => 3]))
        ->call('tickAllIndicators')
        ->assertSet('selectedIndicators', [$logframe->id])
        ->assertSee(__('report_template_wizard.indicators.ticked', ['count' => 3, 'total' => 3]));

    expect($page->get('selectedPlacementTargets'))->toHaveCount(2);
});

test('a free place starts a pending template with the ticked lines and the program template questions', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey, 'extraLibrary' => $extra, 'extraTargetId' => $extraTargetId] = wizardFixture();
    $question = NarrativeQuestion::factory()->create();
    NarrativeQuestion::factory()->create();
    $first = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id, 'name' => 'Education standard']);
    $first->questions()->attach([$question->id => ['sort_order' => 1]]);
    $first->indicators()->attach($extra->id, ['entered_by' => 'meal']);

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->assertSet('step', 4)
        ->assertSet('programTemplateId', (string) $first->id)
        ->assertSet('selectedPlacementTargets', [$extraTargetId])
        ->call('save')->assertHasNoErrors();

    $template = ReportTemplate::query()->sole();
    $page->assertRedirect(route('report-templates.show', $template));
    expect($template->status->value)->toBe('pending')
        ->and($template->program_template_id)->toBe($first->id)
        ->and($template->lines()->pluck('plan_indicator_id')->all())->toBe([$extraTargetId])
        ->and($template->lines()->sole()->entered_by->value)->toBe('meal')
        ->and($template->questions()->pluck('narrative_question_id')->all())->toBe([$question->id]);
});

test('changing Start from re-ticks the indicators, and no program template ticks every one and copies the whole bank', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey, 'extraLibrary' => $extra, 'extraTargetId' => $extraTargetId] = wizardFixture();
    NarrativeQuestion::factory()->count(2)->create();
    $program = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $program->indicators()->attach($extra->id, ['entered_by' => 'project_team']);

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->assertSet('step', 4)
        ->assertSet('selectedPlacementTargets', [$extraTargetId])
        ->set('programTemplateId', '');

    expect($page->get('selectedPlacementTargets'))->toHaveCount(2);

    $page->call('save')->assertHasNoErrors();
    $template = ReportTemplate::query()->sole();
    expect($template->program_template_id)->toBeNull()
        ->and($template->lines()->count())->toBe(2)
        ->and($template->questions()->count())->toBe(NarrativeQuestion::query()->active()->count());
});

test('a target with no project still shows and saves in step 4, since projects are gone', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey, 'extraTargetId' => $extraTargetId] = wizardFixture();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('programTemplateId', '')
        ->assertDontSee(__('report_template_wizard.indicators.none'))
        ->assertSeeHtml('wizard-target-'.$extraTargetId)
        ->call('save')->assertHasNoErrors();

    expect(ReportTemplate::query()->sole()->lines()->count())->toBe(2);
});

/**
 * A logframe indicator of the fixture's first proposal with no target yet,
 * not linked to the library, with the logframe target given.
 */
function wizardLogframeIndicator(array $fixture, ?string $target = '40'): Indicator
{
    return Indicator::factory()->create([
        'result_id' => Result::factory()->type(ResultType::Output)->create(['proposal_id' => $fixture['proposals'][0]->id, 'program_id' => null])->id,
        'library_indicator_id' => null,
        'measure' => IndicatorMeasure::Numeric,
        'target' => $target,
        'name' => 'Households reached by the logframe',
    ]);
}

test('step 4 lists a logframe indicator with no target, its box filled from the logframe, and saving creates the target and the line', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $indicator = wizardLogframeIndicator($fixture);

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('programTemplateId', '')
        ->assertSeeHtml('data-test="wizard-indicator-'.$indicator->id.'"')
        ->assertSet('newTargets.'.$indicator->id, '40')
        ->assertDontSeeHtml('data-test="wizard-no-indicators"');

    expect($page->get('selectedIndicators'))->toContain($indicator->id);

    $page->set('newTargets.'.$indicator->id, '35')->call('save')->assertHasNoErrors();

    $target = PlanIndicator::query()->where('indicator_id', $indicator->id)->sole();
    expect((float) $target->target)->toBe(35.0)
        ->and($indicator->refresh()->library_indicator_id)->not->toBeNull()
        ->and(ReportTemplate::query()->sole()->lines()->where('plan_indicator_id', $target->id)->exists())->toBeTrue();
});

/**
 * The fixture's place row with a target of the indicator already on it, as a
 * legacy target never linked to the library leaves it.
 */
function wizardUnlinkedTarget(array $fixture, Indicator $indicator): PlanIndicator
{
    return Activity::withoutRecording(fn (): PlanIndicator => PlanIndicator::factory()->forProposal($fixture['proposals'][0])->create([
        'indicator_id' => $indicator->id,
        'proposal_location_id' => $fixture['row']->id,
        'target' => '40',
    ]));
}

test('an unlinked indicator that already has a target at the place starts from it, and saving as it opens links it and keeps that one target', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $indicator = wizardLogframeIndicator($fixture, target: '90');
    $existing = wizardUnlinkedTarget($fixture, $indicator);

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('programTemplateId', '')
        ->assertSet('newTargets.'.$indicator->id, '40')
        ->call('save')
        ->assertHasNoErrors();

    expect(PlanIndicator::query()->where('indicator_id', $indicator->id)->pluck('id')->all())->toBe([$existing->id])
        ->and((float) $existing->fresh()->target)->toBe(40.0)
        ->and($indicator->refresh()->library_indicator_id)->not->toBeNull()
        ->and(ReportTemplate::query()->sole()->lines()->where('plan_indicator_id', $existing->id)->exists())->toBeTrue();
});

test('a target changed meanwhile is refused in the wizard\'s own words and nothing is written', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $indicator = wizardLogframeIndicator($fixture);
    $existing = wizardUnlinkedTarget($fixture, $indicator);

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('programTemplateId', '');

    $this->travel(5)->seconds();
    Activity::withoutRecording(fn () => $existing->forceFill(['target' => '55'])->save());

    $page->call('save')
        ->assertHasErrors(['newTargets.'.$indicator->id => __('report_template_wizard.indicators.target_stale'), 'placement' => __('report_template_wizard.indicators.targets_refused')]);

    expect(ReportTemplate::query()->count())->toBe(0)
        ->and((float) $existing->fresh()->target)->toBe(55.0);
});

test('a ticked logframe indicator with no target number is refused and nothing is written', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $indicator = wizardLogframeIndicator($fixture, target: null);

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('programTemplateId', '')
        ->assertSet('newTargets.'.$indicator->id, '')
        ->call('save')->assertHasErrors(['newTargets.'.$indicator->id]);

    expect(ReportTemplate::query()->count())->toBe(0)
        ->and(PlanIndicator::query()->where('indicator_id', $indicator->id)->exists())->toBeFalse();
});

test('a proposal whose logframe has no indicator says so', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    PlanIndicator::query()->where('source_type', 'proposal')->where('source_id', $fixture['proposals'][0]->id)->delete();
    Indicator::query()->whereHas('result', fn ($query) => $query->where('proposal_id', $fixture['proposals'][0]->id))->delete();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->assertSet('step', 4)
        ->assertSeeHtml('data-test="wizard-no-indicators"');
});

test('unticking every indicator shows an error and writes nothing', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->set('selectedPlacementTargets', [])
        ->call('save')->assertHasErrors(['placement']);

    expect(ReportTemplate::query()->count())->toBe(0);
});

test('an occupied place offers to join an existing template or create a separate one', function () {
    ['fixture' => $fixture, 'placement' => $placement, 'template' => $template] = wizardOccupied();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][1]->id, 'place' => $placement->place()->key()])
        ->test('pages::report-templates.create')
        ->assertSet('step', 3)
        ->assertSeeHtml('data-test="way-join-'.$template->id.'"')
        ->assertSeeHtml('data-test="way-create"')
        ->assertDontSeeHtml('data-test="way-new"');
});

test('joining adds the shared indicator and decides the waiting placement', function () {
    ['fixture' => $fixture, 'placement' => $placement, 'template' => $template] = wizardOccupied();

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][1]->id, 'place' => $placement->place()->key()])
        ->test('pages::report-templates.create')
        ->set('way', (string) $template->id)
        ->call('chooseWay')->assertSet('step', 4)
        ->assertDontSeeHtml('data-test="start-from-none"')
        ->assertSee(__('report_templates.placement_shared'))
        ->assertSee(__('report_template_wizard.picked.join', ['names' => $fixture['proposals'][0]->name]))
        ->assertSeeHtml('wire:click="goToStep(3)"')
        ->call('tickNoIndicators')
        ->tap(fn ($page) => expect($page->get('selectedPlacementTargets'))->toBe(array_column(array_filter($page->instance()->targets, fn (array $target): bool => $target['shared']), 'id'))->not->toBeEmpty())
        ->call('tickAllIndicators')
        ->call('save')->assertHasNoErrors()
        ->assertRedirect(route('report-templates.show', $template));

    expect($placement->fresh()->status->value)->toBe('joined')
        ->and($template->proposals()->count())->toBe(2)
        ->and(ReportTemplate::query()->count())->toBe(1);
});

test('a separate report decides the waiting placement as created from the chosen program template', function () {
    ['fixture' => $fixture, 'placement' => $placement] = wizardOccupied();
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $from->indicators()->attach($fixture['library']->id, ['entered_by' => 'project_team']);

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][1]->id, 'place' => $placement->place()->key()])
        ->test('pages::report-templates.create')
        ->set('way', 'create')
        ->call('chooseWay')->assertSet('step', 4)
        ->assertSet('programTemplateId', (string) $from->id)
        ->call('save')->assertHasNoErrors();

    $second = ReportTemplate::query()->orderByDesc('id')->first();
    expect(ReportTemplate::query()->count())->toBe(2)
        ->and($second->program_template_id)->toBe($from->id)
        ->and($placement->fresh()->status->value)->toBe('created');
});

test('the list page links the new button and each waiting placement to the wizard at step 3', function () {
    ['fixture' => $fixture, 'placement' => $placement] = wizardOccupied();
    $link = route('report-templates.create', ['proposal' => $placement->proposal_id, 'place' => $placement->place()->key()]);

    Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->assertSeeHtml('href="'.route('report-templates.create').'"')
        ->call('setFocus', 'placement')
        ->assertSeeHtml('href="'.e($link).'"')
        ->assertDontSeeHtml('wire:click="openPlacement');

    $this->actingAs(mealManager())->get($link)->assertOk()->assertSee(__('report_template_wizard.way.heading'));
});

test('a place the proposal does not report at is not accepted', function () {
    ['fixture' => $fixture] = wizardFixture();

    Livewire::actingAs(mealManager())->test('pages::report-templates.create')
        ->set('proposalId', (string) $fixture['proposals'][0]->id)->call('chooseProposal')
        ->set('placeKey', '999:999:c999')->call('choosePlace')->assertHasErrors(['placeKey'])->assertSet('step', 2);

    expect(ReportTemplate::query()->count())->toBe(0);
});

test('MEAL picks one of several reports at the same place to join', function () {
    ['fixture' => $fixture, 'template' => $first] = wizardOccupied();
    $manager = mealManager();
    $this->actingAs($manager);
    $second = app(CreateReportTemplateForProposal::class)->handle($fixture['proposals'][1], $first->place());
    $third = Proposal::factory()->create([
        'name' => 'Third grant', 'status' => 'approved', 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31',
    ]);
    $thirdRow = ProposalLocation::factory()->complete()->approved()->create(['proposal_id' => $third->id, 'city_id' => $fixture['row']->city_id, 'program_id' => $fixture['row']->program_id, 'sort' => 0]);
    $thirdRow->centers()->create(['center_id' => $first->center_id]);
    donorReportTarget($third, $thirdRow, $fixture['library']);
    app(ReportTemplatePrefiller::class)->prefillForProposal($third);
    $placement = ReportTemplatePlacement::query()->where('proposal_id', $third->id)->sole();

    $page = Livewire::actingAs($manager)
        ->withQueryParams(['proposal' => $third->id, 'place' => $placement->place()->key()])
        ->test('pages::report-templates.create');
    expect($page->instance()->joinableTemplates)->toHaveCount(2);
    $page->set('way', (string) $second->id)->call('chooseWay')->call('save')->assertHasNoErrors();

    expect($first->proposals()->count())->toBe(1)
        ->and($second->proposals()->count())->toBe(2);
});

test('an occupied place that was never prefilled still offers join and a separate report, and both work', function (string $way) {
    $fixture = placementFixture();
    app(ReportTemplatePrefiller::class)->prefillForProposal($fixture['proposals'][0]);
    $template = ReportTemplate::query()->sole();
    expect(ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->exists())->toBeFalse();

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][1]->id, 'place' => $template->place()->key()])
        ->test('pages::report-templates.create')
        ->assertSet('step', 3)
        ->assertSeeHtml('data-test="way-join-'.$template->id.'"')
        ->assertSeeHtml('data-test="way-create"')
        ->set('way', $way === 'join' ? (string) $template->id : 'create')
        ->call('chooseWay')->call('save')->assertHasNoErrors();

    expect(ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->sole()->status->value)->toBe($way === 'join' ? 'joined' : 'created')
        ->and(ReportTemplate::query()->count())->toBe($way === 'join' ? 1 : 2);
})->with(['join', 'create']);

test('a program template of another program, or a target of another proposal, is refused on save', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();
    $foreign = ProgramTemplate::factory()->create();

    $page = Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->assertSet('step', 4)
        ->set('programTemplateId', (string) $foreign->id)->set('selectedPlacementTargets', [$fixture['targets'][0]->id])
        ->call('save')->assertHasErrors(['programTemplateId']);

    $page->set('programTemplateId', '')->set('selectedPlacementTargets', [$fixture['targets'][1]->id])
        ->call('save')->assertHasErrors();

    expect(ReportTemplate::query()->count())->toBe(0);
});

test('a separate report refuses a program template of another program', function () {
    ['fixture' => $fixture, 'placement' => $placement] = wizardOccupied();
    $foreign = ProgramTemplate::factory()->create();
    $this->actingAs(mealManager());

    expect(fn () => app(CreateReportTemplateForProposal::class)->handle($fixture['proposals'][1], $placement->place(), from: $foreign, planIndicatorIds: [$fixture['targets'][1]->id]))
        ->toThrow(ValidationException::class);
    expect(ReportTemplate::query()->count())->toBe(1);
});

test('a place the proposal already reports at cannot be chosen again', function () {
    ['fixture' => $fixture, 'template' => $template] = wizardOccupied();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id])
        ->test('pages::report-templates.create')
        ->assertSet('step', 2)
        ->assertSeeHtml('data-place-state="done"')
        ->set('placeKey', $template->place()->key())->call('choosePlace')->assertHasErrors(['placeKey'])->assertSet('step', 2);
});

test('a proposal at two governorates gets one template per place, the second place picked on its own', function () {
    $fixture = placementFixture();
    $proposal = $fixture['proposals'][0];
    $secondCity = insertHrCity('Idlib');
    $secondCenter = insertHrCenter($secondCity, 'Idlib center', 'مركز إدلب');
    $row = Activity::withoutRecording(fn (): ProposalLocation => ProposalLocation::factory()->approved()->create([
        'proposal_id' => $proposal->id, 'city_id' => $secondCity, 'program_id' => $fixture['program']->id, 'city_wide' => false,
        'responsible_employee_id' => $fixture['responsibleId'], 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
    ]));
    $row->centers()->create(['center_id' => $secondCenter]);
    donorReportTarget($proposal, $row->fresh(), $fixture['library']);
    $manager = mealManager();

    $page = Livewire::actingAs($manager)->test('pages::report-templates.create')
        ->set('proposalId', (string) $proposal->id)->call('chooseProposal')->assertSet('step', 2)->assertSet('placeKey', '');
    $keys = array_column($page->instance()->places, 'key');
    expect($keys)->toHaveCount(2);

    $page->set('placeKey', $keys[0])->call('choosePlace')->assertSet('step', 4)->call('save')->assertHasNoErrors();

    Livewire::actingAs($manager)->test('pages::report-templates.create')
        ->set('proposalId', (string) $proposal->id)->call('chooseProposal')->assertSet('step', 2)
        ->assertSet('placeKey', $keys[1])
        ->call('choosePlace')->assertSet('step', 4)->call('save')->assertHasNoErrors();

    expect(ReportTemplate::query()->pluck('city_id')->sort()->values()->all())->toBe(collect([$fixture['cityId'], $secondCity])->sort()->values()->all());
});

test('field work (no center) starts through the wizard', function () {
    $fixture = placementFixture(cityWide: true);
    $place = collect(app(PlaceBridge::class)->placesOfProposal($fixture['proposals'][0]))->first();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $place->key()])
        ->test('pages::report-templates.create')->assertSet('step', 4)->call('save')->assertHasNoErrors();

    $template = ReportTemplate::query()->sole();
    expect($template->city_wide)->toBeTrue()->and($template->center_id)->toBeNull();
});

test('going back to step 1 and changing the proposal builds the template for the new proposal only', function () {
    $fixture = placementFixture();

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.create')
        ->set('proposalId', (string) $fixture['proposals'][0]->id)->call('chooseProposal')
        ->call('choosePlace')->assertSet('step', 4)
        ->call('goToStep', 1)->assertSet('step', 1)
        ->set('proposalId', (string) $fixture['proposals'][1]->id)->call('chooseProposal')->assertSet('step', 2)
        ->call('choosePlace')->assertSet('step', 4)
        ->call('save')->assertHasNoErrors();

    $template = ReportTemplate::query()->sole();
    expect($template->proposals()->pluck('proposals.id')->all())->toBe([$fixture['proposals'][1]->id])
        ->and($template->lines()->pluck('plan_indicator_id')->all())->toBe([$fixture['targets'][1]->id]);
});

test('joining, then going back to choose a separate report, starts from a program template again', function () {
    ['fixture' => $fixture, 'placement' => $placement, 'template' => $existing] = wizardOccupied();
    $programTemplate = Activity::withoutRecording(fn () => ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]));
    $programTemplate->indicators()->attach($fixture['library']->id, ['entered_by' => 'project_team']);

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][1]->id, 'place' => $placement->place()->key()])
        ->test('pages::report-templates.create')->assertSet('step', 3)
        ->set('way', (string) $existing->id)->call('chooseWay')->assertSet('step', 4)->assertSet('programTemplateId', '')
        ->call('goToStep', 3)->assertSet('step', 3)
        ->set('way', 'create')->call('chooseWay')->assertSet('step', 4)->assertSet('programTemplateId', (string) $programTemplate->id)
        ->call('save')->assertHasNoErrors();

    expect(ReportTemplate::query()->count())->toBe(2)
        ->and($placement->fresh()->status->value)->toBe('created');
});

test('no role but the MEAL Manager opens the wizard', function (string $role) {
    holdMealManagerSlot();
    $user = userWithRole($role, insertHrEmployee());

    $this->actingAs($user)->get(route('report-templates.create'))->assertForbidden();
    Livewire::actingAs($user)->test('pages::report-templates.create')->assertForbidden();
})->with(['MEAL', 'Managers', 'General Manager', 'Public Relations Manager', 'Public Relations', 'Team Member', 'Financial', 'Media Team']);

test('the wizard steps, the list and the library pages show no raw translation key', function (string $locale) {
    app()->setLocale($locale);
    ['fixture' => $fixture] = wizardOccupied();
    $programTemplate = Activity::withoutRecording(fn () => ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]));
    $manager = mealManager();
    $manager->forceFill(['locale' => $locale])->save();

    $page = Livewire::actingAs($manager)->test('pages::report-templates.create');
    $html = [$page->html()];
    $html[] = $page->set('proposalId', (string) $fixture['proposals'][1]->id)->call('chooseProposal')->html();
    $html[] = $page->call('choosePlace')->html();
    $html[] = $page->set('way', 'create')->call('chooseWay')->html();
    $html[] = Livewire::actingAs($manager)->test('pages::report-templates.index')->call('setFocus', 'placement')->html();
    $html[] = Livewire::actingAs($manager)->test('pages::report-templates.library.index')->html();
    $html[] = Livewire::actingAs($manager)->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])->call('startEditing')->html();

    foreach ($html as $chunk) {
        expect($chunk)->not->toMatch('/\b(report_template_wizard|program_templates|report_templates|extra_fields|narrative_questions)\.[a-z_]+/');
    }
})->with(['en', 'ar']);

test('the wizard says so when no donor-approved proposal has a place', function () {
    Proposal::factory()->create(['status' => ProposalStatus::Submitted]);

    Livewire::actingAs(mealManager())->test('pages::report-templates.create')
        ->assertSee(__('report_template_wizard.proposal.empty'))
        ->call('chooseProposal')->assertHasErrors('proposalId')->assertSet('step', 1);
});

test('a second press on Save adds nothing', function () {
    ['fixture' => $fixture, 'placeKey' => $placeKey] = wizardFixture();

    Livewire::actingAs(mealManager())
        ->withQueryParams(['proposal' => $fixture['proposals'][0]->id, 'place' => $placeKey])
        ->test('pages::report-templates.create')
        ->call('save')->assertHasNoErrors()
        ->call('save');

    expect(ReportTemplate::query()->count())->toBe(1);
});
