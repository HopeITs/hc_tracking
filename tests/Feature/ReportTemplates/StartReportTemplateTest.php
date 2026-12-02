<?php

use App\Actions\ReportTemplates\CreateReportTemplateForProposal;
use App\Actions\ReportTemplates\JoinReportTemplate;
use App\Actions\ReportTemplates\StartReportTemplate;
use App\Enums\ReportTemplateLineStatus;
use App\Models\LibraryIndicator;
use App\Models\NarrativeQuestion;
use App\Models\ProgramTemplate;
use App\Models\ReportTemplate;
use App\Models\ReportTemplatePlacement;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use App\Support\ReportTemplatePrefiller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/*
| Starting a report template at a free place (Report Template Builder, Task
| 1.5): the MEAL Manager picks the proposal's place, the lines to report and
| a program template to start from; the template is made pending with those
| lines and the questions of the program template (or the whole active bank).
*/

/**
 * The place of the fixture's first proposal and its target ids.
 *
 * @return array{fixture: array<string, mixed>, place: ReportPlace, targetIds: list<int>}
 */
function startFixture(): array
{
    $fixture = placementFixture();
    $place = collect(app(PlaceBridge::class)->placesOfProposal($fixture['proposals'][0]))->first();

    return ['fixture' => $fixture, 'place' => $place, 'targetIds' => [$fixture['targets'][0]->id]];
}

test('a free place gets a pending template with the chosen lines and the whole active bank when nothing is started from', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = startFixture();
    $bank = NarrativeQuestion::factory()->count(2)->create();
    NarrativeQuestion::factory()->inactive()->create();

    $this->actingAs(mealManager());
    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, null, $targetIds);

    expect($template->status->value)->toBe('pending')
        ->and($template->program_template_id)->toBeNull()
        ->and($template->lines()->pluck('plan_indicator_id')->all())->toBe($targetIds)
        ->and($template->lines()->first()->status)->toBe(ReportTemplateLineStatus::Pending)
        ->and($template->questions()->pluck('narrative_question_id')->all())->toEqualCanonicalizing(NarrativeQuestion::query()->active()->pluck('id')->all())
        ->and($template->proposals()->pluck('proposals.id')->all())->toBe([$fixture['proposals'][0]->id])
        ->and(ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][0]->id)->sole()->status->value)->toBe('created');
    expect($bank)->toHaveCount(2);
});

test('starting from a program template copies its chosen questions in its order and its entered-by choices', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = startFixture();
    $first = NarrativeQuestion::factory()->create();
    $second = NarrativeQuestion::factory()->create();
    NarrativeQuestion::factory()->create();
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $from->questions()->attach([$second->id => ['sort_order' => 1], $first->id => ['sort_order' => 2]]);
    $from->indicators()->attach($fixture['library']->id, ['entered_by' => 'meal']);

    $this->actingAs(mealManager());
    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, $from, $targetIds);

    expect($template->program_template_id)->toBe($from->id)
        ->and($template->questions()->orderBy('sort_order')->pluck('narrative_question_id')->all())->toBe([$second->id, $first->id])
        ->and($template->lines()->sole()->entered_by->value)->toBe('meal');
});

test('an occupied place cannot be started, only joined or made separate', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = startFixture();
    $this->actingAs(mealManager());
    app(ReportTemplatePrefiller::class)->prefillForProposal($fixture['proposals'][0]);

    expect(fn () => app(StartReportTemplate::class)->handle($fixture['proposals'][1], $place, null, [$fixture['targets'][1]->id]))
        ->toThrow(ValidationException::class);
    expect(ReportTemplate::query()->count())->toBe(1);
});

test('a template needs at least one line and only lines of the proposal at the place', function () {
    ['fixture' => $fixture, 'place' => $place] = startFixture();
    $this->actingAs(mealManager());

    expect(fn () => app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, null, []))->toThrow(ValidationException::class)
        ->and(fn () => app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, null, [$fixture['targets'][1]->id]))->toThrow(ValidationException::class);
    expect(ReportTemplate::query()->count())->toBe(0);
});

test('a program template of another program is refused', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = startFixture();
    $other = ProgramTemplate::factory()->create();
    $this->actingAs(mealManager());

    expect(fn () => app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, $other, $targetIds))->toThrow(ValidationException::class);
    expect(ReportTemplate::query()->count())->toBe(0);
});

test('only the MEAL Manager starts a template', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = startFixture();
    $this->actingAs(userWithRole('MEAL', insertHrEmployee()));

    expect(fn () => app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, null, $targetIds))->toThrow(AuthorizationException::class);
    expect(ReportTemplate::query()->count())->toBe(0);
});

test('creating a separate report from a program template keeps the program template and the ticked lines only', function () {
    ['fixture' => $fixture, 'place' => $place] = startFixture();
    $this->actingAs(mealManager());
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillForProposal($fixture['proposals'][0]);
    $prefiller->prefillForProposal($fixture['proposals'][1]);
    $extra = LibraryIndicator::factory()->create(['frequency' => 'monthly', 'collected_by' => 'project_team', 'measure' => 'numeric', 'denominator_basis' => null]);
    donorReportTarget($fixture['proposals'][1], $fixture['project'], $extra);
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $question = NarrativeQuestion::factory()->create();
    $from->questions()->attach([$question->id => ['sort_order' => 1]]);

    $template = app(CreateReportTemplateForProposal::class)->handle($fixture['proposals'][1], $place, from: $from, planIndicatorIds: [$fixture['targets'][1]->id]);

    expect($template->program_template_id)->toBe($from->id)
        ->and($template->lines()->pluck('plan_indicator_id')->all())->toBe([$fixture['targets'][1]->id])
        ->and($template->questions()->pluck('narrative_question_id')->all())->toBe([$question->id])
        ->and(ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->sole()->status->value)->toBe('created');
});

test('a later prefill never re-adds a line the MEAL Manager left unticked when starting or creating', function () {
    ['fixture' => $fixture, 'place' => $place, 'targetIds' => $targetIds] = startFixture();
    $extra = LibraryIndicator::factory()->create(['frequency' => 'monthly', 'collected_by' => 'project_team', 'measure' => 'numeric', 'denominator_basis' => null]);
    $leftOut = donorReportTarget($fixture['proposals'][0], $fixture['project'], $extra);
    $this->actingAs(mealManager());

    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, null, $targetIds);
    app(ReportTemplatePrefiller::class)->prefillForProposal($fixture['proposals'][0]);

    expect($template->lines()->pluck('plan_indicator_id')->all())->toBe($targetIds)
        ->and($template->lines()->where('plan_indicator_id', $leftOut->id)->exists())->toBeFalse();
});

test('joining gives the added lines the entered-by of the joined template program template', function () {
    ['fixture' => $fixture, 'place' => $place] = startFixture();
    $extra = LibraryIndicator::factory()->create(['frequency' => 'monthly', 'collected_by' => 'project_team', 'measure' => 'numeric', 'denominator_basis' => null]);
    $extraTarget = donorReportTarget($fixture['proposals'][1], $fixture['project'], $extra);
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $from->indicators()->attach([$fixture['library']->id => ['entered_by' => 'meal'], $extra->id => ['entered_by' => 'meal']]);
    $this->actingAs(mealManager());
    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, $from, [$fixture['targets'][0]->id]);
    app(ReportTemplatePrefiller::class)->prefillForProposal($fixture['proposals'][1]);

    app(JoinReportTemplate::class)->handle($fixture['proposals'][1], $template, [$extraTarget->id]);

    expect($template->lines()->where('plan_indicator_id', $extraTarget->id)->sole()->entered_by->value)->toBe('meal');
});

test('joining keeps the joined template as it is and adds the shared line plus the ticked extras', function () {
    ['fixture' => $fixture] = startFixture();
    $this->actingAs(mealManager());
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillForProposal($fixture['proposals'][0]);
    $prefiller->prefillForProposal($fixture['proposals'][1]);
    $existing = ReportTemplate::query()->sole();
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);

    $template = app(JoinReportTemplate::class)->handle($fixture['proposals'][1], $existing, [], from: $from);

    expect($template->is($existing))->toBeTrue()
        ->and($template->program_template_id)->toBeNull()
        ->and($template->proposals()->count())->toBe(2)
        ->and(ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->sole()->status->value)->toBe('joined');
});
