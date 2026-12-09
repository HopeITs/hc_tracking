<?php

use App\Actions\ProgramTemplates\ApplyProgramTemplate;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\MonthlyReportAnswer;
use App\Models\NarrativeQuestion;
use App\Models\ProgramTemplate;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateQuestion;
use App\Notifications\ActivityPresenter;
use Illuminate\Auth\Access\AuthorizationException;

/*
| Applying a program template (Task 1.8): "new report templates only" touches
| nothing running; "new ones and the running" adds newly chosen bank questions
| as copies and switches off (never deletes) questions no longer chosen.
*/

/**
 * A program template choosing the given bank questions, with two running
 * report templates made from it, each already holding the first question.
 *
 * @return array{template: ProgramTemplate, running: array<int, ReportTemplate>, kept: NarrativeQuestion, removed: NarrativeQuestion, added: NarrativeQuestion}
 */
function applyScenario(): array
{
    return Activity::withoutRecording(function (): array {
        $kept = NarrativeQuestion::factory()->create();
        $removed = NarrativeQuestion::factory()->create();
        $added = NarrativeQuestion::factory()->create();

        $template = ProgramTemplate::factory()->create();
        $template->questions()->attach([$kept->id => ['sort_order' => 1], $removed->id => ['sort_order' => 2]]);
        $template->forceFill(['applied_question_ids' => [$kept->id, $removed->id]])->save();

        $running = [];

        foreach (range(1, 2) as $ignored) {
            $report = ReportTemplate::factory()->create(['program_id' => $template->program_id, 'program_template_id' => $template->id]);

            foreach ([$kept, $removed] as $question) {
                ReportTemplateQuestion::factory()->create([
                    'report_template_id' => $report->id,
                    'narrative_question_id' => $question->id,
                    'text_ar' => $question->text_ar,
                ]);
            }

            $running[] = $report;
        }

        // The MEAL Manager now ticks the new question and unticks the removed one.
        $template->questions()->sync([$kept->id => ['sort_order' => 1], $added->id => ['sort_order' => 2]]);
        $template->forceFill(['has_unapplied_changes' => true])->save();

        return ['template' => $template, 'running' => $running, 'kept' => $kept, 'removed' => $removed, 'added' => $added];
    });
}

test('applying to new report templates only touches no running template and clears the flag', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    $touched = app(ApplyProgramTemplate::class)->handle($made['template'], false);

    expect($touched)->toBe(0)
        ->and($made['template']->fresh()->has_unapplied_changes)->toBeFalse();

    foreach ($made['running'] as $report) {
        expect($report->questions()->count())->toBe(2)
            ->and($report->questions()->active()->count())->toBe(2);
    }
});

test('applying to the running adds the new question to both and switches off the removed one, keeping its answers', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    $answered = $made['running'][0]->questions()->where('narrative_question_id', $made['removed']->id)->sole();
    $answer = Activity::withoutRecording(fn (): MonthlyReportAnswer => MonthlyReportAnswer::factory()->create(['report_template_question_id' => $answered->id]));

    $touched = app(ApplyProgramTemplate::class)->handle($made['template'], true);

    expect($touched)->toBe(2)
        ->and($made['template']->fresh()->has_unapplied_changes)->toBeFalse();

    foreach ($made['running'] as $report) {
        $questions = $report->questions()->get()->keyBy('narrative_question_id');

        expect($questions->has($made['added']->id))->toBeTrue()
            ->and($questions[$made['added']->id]->is_active)->toBeTrue()
            ->and($questions[$made['added']->id]->text_ar)->toBe($made['added']->text_ar)
            ->and($questions[$made['kept']->id]->is_active)->toBeTrue()
            ->and($questions[$made['removed']->id]->is_active)->toBeFalse();
    }

    expect($answered->fresh())->not->toBeNull()
        ->and($answer->fresh()->report_template_question_id)->toBe($answered->id)
        ->and(Activity::query()->where('event', 'report_template.program_template_applied')->count())->toBe(2);
});

test('applying leaves a question of the template that is its own, and a second apply changes nothing', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    $own = Activity::withoutRecording(fn (): ReportTemplateQuestion => ReportTemplateQuestion::factory()->create(['report_template_id' => $made['running'][0]->id]));

    app(ApplyProgramTemplate::class)->handle($made['template'], true);

    expect($own->fresh()->is_active)->toBeTrue()
        ->and(app(ApplyProgramTemplate::class)->handle($made['template'], true))->toBe(0);
});

test('a newly chosen question that was switched off in a running template comes back on, an older choice stays as the template left it', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    $off = Activity::withoutRecording(fn (): ReportTemplateQuestion => ReportTemplateQuestion::factory()->inactive()->create([
        'report_template_id' => $made['running'][1]->id,
        'narrative_question_id' => $made['added']->id,
        'text_ar' => $made['added']->text_ar,
    ]));
    $older = $made['running'][1]->questions()->where('narrative_question_id', $made['kept']->id)->sole();
    $older->forceFill(['is_active' => false])->save();

    app(ApplyProgramTemplate::class)->handle($made['template'], true);

    expect($off->fresh()->is_active)->toBeTrue()->and($older->fresh()->is_active)->toBeFalse()
        ->and($made['running'][1]->questions()->where('narrative_question_id', $made['added']->id)->count())->toBe(1);
});

test('a bank question added directly to a running template stays on after apply', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    $direct = Activity::withoutRecording(function () use ($made): ReportTemplateQuestion {
        $extra = NarrativeQuestion::factory()->create();

        return ReportTemplateQuestion::factory()->create([
            'report_template_id' => $made['running'][0]->id,
            'narrative_question_id' => $extra->id,
            'text_ar' => $extra->text_ar,
        ]);
    });

    app(ApplyProgramTemplate::class)->handle($made['template'], true);

    expect($direct->fresh()->is_active)->toBeTrue()
        ->and($made['template']->fresh()->applied_question_ids)->toEqualCanonicalizing([$made['kept']->id, $made['added']->id]);
});

test('new only keeps the snapshot so a later apply to the running still carries the change', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    expect(app(ApplyProgramTemplate::class)->handle($made['template'], false))->toBe(0)
        ->and($made['template']->fresh()->applied_question_ids)->toEqualCanonicalizing([$made['kept']->id, $made['removed']->id])
        ->and(app(ApplyProgramTemplate::class)->handle($made['template']->fresh(), true))->toBe(2);
});

test('the applied notification names the program template', function () {
    $made = applyScenario();
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));
    $made['template']->forceFill(['name' => 'Education standard'])->save();

    app(ApplyProgramTemplate::class)->handle($made['template'], true);

    $activity = Activity::query()->where('event', 'report_template.program_template_applied')->firstOrFail();

    foreach (['en', 'ar'] as $locale) {
        $sentence = app(ActivityPresenter::class)->sentence($activity, $locale);

        expect($sentence)->toContain('Education standard')->not->toContain(':program_template')->not->toStartWith('notifications.');
    }
});

test('only the MEAL Manager applies', function () {
    $made = applyScenario();
    holdMealManagerSlot();
    $this->actingAs(userWithRole('MEAL', insertHrEmployee()));

    expect(fn () => app(ApplyProgramTemplate::class)->handle($made['template'], true))->toThrow(AuthorizationException::class);
    expect($made['template']->fresh()->has_unapplied_changes)->toBeTrue();
});

test('the apply bar buttons on the program template page apply the change', function () {
    $made = applyScenario();

    Livewire\Livewire::actingAs(userWithRole('MEAL', holdMealManagerSlot()))->test('pages::report-templates.library.show', ['programTemplate' => $made['template']])
        ->assertSee('New ones and the 2 running')
        ->call('apply', true);

    expect($made['template']->fresh()->has_unapplied_changes)->toBeFalse()
        ->and($made['running'][0]->questions()->where('narrative_question_id', $made['added']->id)->exists())->toBeTrue();
});

test('a program template with no kind of supporting file leaves the running templates their own kinds', function () {
    $made = applyScenario();
    $kind = Activity::withoutRecording(fn (): EvidenceType => EvidenceType::factory()->create());
    $made['running'][0]->requiredFileTypes()->sync([$kind->id]);
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    app(ApplyProgramTemplate::class)->handle($made['template'], true);

    expect($made['running'][0]->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$kind->id]);
});

test('a chosen question switched off in the bank is not added to the running templates until it is switched back on', function () {
    $made = applyScenario();
    Activity::withoutRecording(fn () => $made['added']->forceFill(['is_active' => false])->save());
    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()));

    app(ApplyProgramTemplate::class)->handle($made['template'], true);

    expect($made['running'][0]->questions()->where('narrative_question_id', $made['added']->id)->exists())->toBeFalse()
        ->and($made['template']->fresh()->applied_question_ids)->toEqualCanonicalizing([$made['kept']->id]);

    Activity::withoutRecording(fn () => $made['added']->forceFill(['is_active' => true])->save());
    app(ApplyProgramTemplate::class)->handle($made['template']->fresh(), true);

    expect($made['running'][0]->questions()->where('narrative_question_id', $made['added']->id)->where('is_active', true)->exists())->toBeTrue();
});
