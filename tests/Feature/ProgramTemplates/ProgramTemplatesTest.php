<?php

use App\Actions\ProgramTemplates\UpdateProgramTemplateChoices;
use App\Enums\IndicatorCollector;
use App\Models\Activity;
use App\Models\LibraryIndicator;
use App\Models\NarrativeQuestion;
use App\Models\Program;
use App\Models\ProgramTemplate;
use App\Models\ProgramTemplateField;
use App\Models\Proposal;
use App\Models\Result;
use App\Models\User;
use App\Support\DefaultNarrativeQuestions;
use App\Support\DefaultProgramTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| The Library (Task 1.8): program templates and the question bank. The MEAL
| Manager builds; MEAL officers, the General Manager and Public Relations read;
| managers are refused.
*/

function libraryManager(): User
{
    return userWithRole('MEAL', holdMealManagerSlot());
}

function libraryTemplate(array $attributes = []): ProgramTemplate
{
    return Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create($attributes));
}

test('the MEAL Manager creates a program template from the library', function () {
    $program = Program::factory()->create();

    Livewire::actingAs(libraryManager())->test('pages::report-templates.library.index')
        ->call('openNewModal')
        ->assertSet('showNewModal', true)
        ->set('newProgramId', (string) $program->id)
        ->set('newName', '  Education standard  ')
        ->call('createTemplate')
        ->assertRedirect();

    $template = ProgramTemplate::query()->sole();

    expect($template->name)->toBe('Education standard')
        ->and($template->program_id)->toBe($program->id)
        ->and($template->has_unapplied_changes)->toBeFalse();
});

test('a new program template needs a name and a program', function () {
    Livewire::actingAs(libraryManager())->test('pages::report-templates.library.index')
        ->call('openNewModal')
        ->call('createTemplate')
        ->assertHasErrors(['newName', 'newProgramId']);

    expect(ProgramTemplate::query()->count())->toBe(0);
});

test('the MEAL Manager renames a program template', function () {
    $template = libraryTemplate(['name' => 'Old name']);

    Livewire::actingAs(libraryManager())->test('pages::report-templates.library.show', ['programTemplate' => $template])
        ->set('name', 'New name')
        ->call('saveName')
        ->assertHasNoErrors();

    expect($template->fresh()->name)->toBe('New name');
});

test('the MEAL Manager duplicates a program template with its choices', function () {
    $template = libraryTemplate(['name' => 'Standard']);
    $indicator = LibraryIndicator::factory()->create();
    $question = NarrativeQuestion::factory()->create();
    $template->indicators()->attach($indicator->id, ['entered_by' => 'meal']);
    $template->questions()->attach($question->id, ['sort_order' => 1]);
    $template->forceFill(['tracks_people_reached' => false, 'splits_by_age' => true, 'age_groups' => ['0–9', '10+']])->save();
    $fields = Activity::withoutRecording(fn (): array => [
        ProgramTemplateField::factory()->create(['program_template_id' => $template->id, 'label_en' => 'Second', 'sort_order' => 2, 'is_required' => true]),
        ProgramTemplateField::factory()->create(['program_template_id' => $template->id, 'label_en' => 'First', 'sort_order' => 1]),
    ]);

    Livewire::actingAs(libraryManager())->test('pages::report-templates.library.show', ['programTemplate' => $template])
        ->call('duplicate')
        ->assertRedirect();

    $copy = ProgramTemplate::query()->whereKeyNot($template->id)->sole();
    $copiedFields = $copy->fields()->get();

    expect($copy->name)->toBe('Standard (copy)')
        ->and($copy->program_id)->toBe($template->program_id)
        ->and($copy->has_unapplied_changes)->toBeFalse()
        ->and($copy->indicators->pluck('id')->all())->toBe([$indicator->id])
        ->and($copy->indicators->first()->pivot->entered_by)->toBe('meal')
        ->and($copy->questions->pluck('id')->all())->toBe([$question->id])
        ->and($copy->tracks_people_reached)->toBeFalse()
        ->and($copy->splits_by_age)->toBeTrue()
        ->and($copy->age_groups)->toBe(['0–9', '10+'])
        ->and($copiedFields->pluck('label_en')->all())->toBe(['First', 'Second'])
        ->and($copiedFields->pluck('sort_order')->all())->toBe([1, 2])
        ->and($copiedFields->last()->is_required)->toBeTrue()
        ->and($copiedFields->pluck('id')->intersect(collect($fields)->pluck('id'))->all())->toBe([])
        ->and($template->fields()->count())->toBe(2);
});

test('ticking an indicator or a question marks the program template unapplied', function () {
    $template = libraryTemplate();
    $indicator = LibraryIndicator::factory()->create(['collected_by' => IndicatorCollector::Meal]);
    $question = NarrativeQuestion::factory()->create();

    $page = Livewire::actingAs(libraryManager())->test('pages::report-templates.library.show', ['programTemplate' => $template]);

    $page->call('toggleIndicator', $indicator->id);

    $template->refresh();
    expect($template->has_unapplied_changes)->toBeTrue()
        ->and($template->indicators->first()->pivot->entered_by)->toBe('meal');

    $template->forceFill(['has_unapplied_changes' => false])->save();

    $page->call('setEnteredBy', $indicator->id, 'project_team');
    expect($template->fresh()->has_unapplied_changes)->toBeTrue()
        ->and($template->fresh()->indicators->first()->pivot->entered_by)->toBe('project_team');

    $template->forceFill(['has_unapplied_changes' => false])->save();

    $page->call('toggleQuestion', $question->id);
    expect($template->fresh()->has_unapplied_changes)->toBeTrue()
        ->and($template->fresh()->questions->pluck('id')->all())->toBe([$question->id]);

    $page->call('toggleQuestion', $question->id);
    expect($template->fresh()->questions)->toHaveCount(0);
});

test('the sticky apply bar shows only while changes are unapplied', function () {
    $template = libraryTemplate();
    $manager = libraryManager();

    Livewire::actingAs($manager)->test('pages::report-templates.library.show', ['programTemplate' => $template])
        ->assertDontSeeHtml('data-test="apply-bar"');

    $template->forceFill(['has_unapplied_changes' => true])->save();

    Livewire::actingAs($manager)->test('pages::report-templates.library.show', ['programTemplate' => $template])
        ->assertSeeHtml('data-test="apply-bar"');
});

test('MEAL officers, the General Manager and Public Relations read the library and the program template but cannot change them', function (string $role) {
    holdMealManagerSlot();
    $template = libraryTemplate();
    $question = NarrativeQuestion::factory()->create();
    $user = userWithRole($role, insertHrEmployee());

    $this->actingAs($user)->get(route('report-templates.library.index'))->assertOk()->assertDontSeeHtml('data-test="new-program-template"');
    $this->actingAs($user)->get(route('report-templates.library.show', $template))->assertOk()->assertDontSeeHtml('data-test="duplicate-program-template"');
    $this->actingAs($user)->get(route('report-templates.library.index', ['tab' => 'bank']))->assertOk()->assertSeeHtml('data-test="bank-read-only"')->assertDontSeeHtml('data-test="create-narrative-question"');

    Livewire::actingAs($user)->test('pages::report-templates.library.index')->call('openNewModal')->assertForbidden();
    Livewire::actingAs($user)->test('pages::report-templates.library.show', ['programTemplate' => $template])->call('toggleQuestion', $question->id)->assertForbidden();
    Livewire::actingAs($user)->test('pages::report-templates.library.show', ['programTemplate' => $template])->call('apply', true)->assertForbidden();

    expect($template->fresh()->questions)->toHaveCount(0);
})->with(['MEAL', 'General Manager', 'Public Relations Manager', 'Public Relations']);

test('a program manager and a center manager are refused the library', function () {
    $template = libraryTemplate();
    $manager = userWithRole('Managers', insertHrEmployee());

    $this->actingAs($manager)->get(route('report-templates.library.index'))->assertForbidden();
    $this->actingAs($manager)->get(route('report-templates.library.show', $template))->assertForbidden();
});

test('the question bank tab reuses the narrative question actions for the MEAL Manager', function () {
    $page = Livewire::actingAs(libraryManager())->test('pages::report-templates.library.index', ['tab' => 'bank'])
        ->call('openCreateModal')
        ->set('textAr', 'سؤال جديد')
        ->set('textEn', 'A new question')
        ->set('questionFrequency', 'monthly')
        ->call('saveQuestion')
        ->assertHasNoErrors();

    $question = NarrativeQuestion::query()->sole();

    expect($question->text_en)->toBe('A new question')
        ->and($question->is_active)->toBeTrue();

    $page->call('confirmDeactivate', $question->id)->call('deactivateQuestion');

    expect($question->fresh()->is_active)->toBeFalse();
});

test('a MEAL officer cannot edit the bank from the library even though the old page let MEAL', function () {
    holdMealManagerSlot();
    $officer = userWithRole('MEAL', insertHrEmployee());
    $question = NarrativeQuestion::factory()->create();

    Livewire::actingAs($officer)->test('pages::report-templates.library.index', ['tab' => 'bank'])->call('openCreateModal')->assertForbidden();
    Livewire::actingAs($officer)->test('pages::report-templates.library.index', ['tab' => 'bank'])->call('moveQuestion', $question->id, 'down')->assertForbidden();
});

test('the old narrative questions address redirects to the bank tab of the library', function () {
    $this->actingAs(libraryManager())->get('/admin/narrative-questions')
        ->assertRedirect(route('report-templates.library.index', ['tab' => 'bank']));
});

test('choices outside the template are refused: inactive or other-program indicators and inactive questions', function () {
    $template = libraryTemplate();
    $this->actingAs(libraryManager());
    $action = app(UpdateProgramTemplateChoices::class);

    $otherProgram = LibraryIndicator::factory()->create(['program_id' => Program::factory()->create()->id]);
    $inactive = LibraryIndicator::factory()->create(['is_active' => false]);
    $inactiveQuestion = NarrativeQuestion::factory()->inactive()->create();

    expect(fn () => $action->handle($template, [$otherProgram->id => 'meal'], []))->toThrow(ValidationException::class)
        ->and(fn () => $action->handle($template, [$inactive->id => 'meal'], []))->toThrow(ValidationException::class)
        ->and(fn () => $action->handle($template, [], [$inactiveQuestion->id]))->toThrow(ValidationException::class);

    expect($template->indicators()->count())->toBe(0)->and($template->questions()->count())->toBe(0);
});

test('the library groups program templates by program', function () {
    $program = Program::factory()->create();
    libraryTemplate(['program_id' => $program->id, 'name' => 'Alpha standard']);
    libraryTemplate(['program_id' => $program->id, 'name' => 'Beta standard']);

    $this->actingAs(libraryManager())->get(route('report-templates.library.index'))
        ->assertOk()
        ->assertSee('Alpha standard')
        ->assertSee('Beta standard')
        ->assertSeeHtml('data-library-program="'.$program->id.'"');
});

test('the seeding rule makes one standard template per active program from its framework and the bank', function () {
    $program = Program::factory()->create(['name_en' => 'Health']);
    Program::factory()->create(['is_active' => false]);
    $library = LibraryIndicator::factory()->create(['collected_by' => IndicatorCollector::Meal]);
    $other = LibraryIndicator::factory()->create();
    $first = NarrativeQuestion::factory()->create();
    $second = NarrativeQuestion::factory()->create();
    NarrativeQuestion::factory()->inactive()->create();

    Activity::withoutRecording(function () use ($program, $library, $other): void {
        $result = Result::factory()->create(['program_id' => $program->id, 'proposal_id' => null]);
        DB::table('indicators')->insert(['name' => 'In framework', 'result_id' => $result->id, 'library_indicator_id' => $library->id, 'created_at' => now(), 'updated_at' => now()]);
        $proposalResult = Result::factory()->create(['program_id' => $program->id, 'proposal_id' => Proposal::factory()->create()->id]);
        DB::table('indicators')->insert(['name' => 'In a proposal', 'result_id' => $proposalResult->id, 'library_indicator_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
    });

    expect(DefaultProgramTemplates::ensure())->toBe(1);

    $template = ProgramTemplate::query()->sole();

    expect($template->program_id)->toBe($program->id)
        ->and($template->name)->toBe('Health – standard')
        ->and($template->indicators->pluck('id')->all())->toBe([$library->id])
        ->and($template->indicators->first()->pivot->entered_by)->toBe('meal')
        ->and($template->questions->pluck('id')->all())->toBe([$first->id, $second->id]);

    expect(DefaultProgramTemplates::ensure())->toBe(0)
        ->and(ProgramTemplate::query()->count())->toBe(1);
});

test('the MEAL-section questions that arrive later join only the standard templates nobody edited', function () {
    $this->travelTo('2026-12-01 09:00:00');
    $untouched = Program::factory()->create(['name_en' => 'Health']);
    $edited = Program::factory()->create(['name_en' => 'Education']);
    $first = NarrativeQuestion::factory()->create();

    expect(DefaultProgramTemplates::ensure())->toBe(2);

    $this->travelTo('2026-12-02 09:00:00');
    $editedTemplate = ProgramTemplate::query()->where('program_id', $edited->id)->sole();
    $editedTemplate->forceFill(['name' => 'Education – standard'])->touch();

    DefaultNarrativeQuestions::ensure();
    $meal = NarrativeQuestion::query()->whereIn('text_en', ['Activities implemented this month', 'Accountability and feedback'])->orderBy('sort_order')->pluck('id')->all();

    expect(DefaultProgramTemplates::ensure())->toBe(0)
        ->and(DefaultProgramTemplates::ensure())->toBe(0);

    $standard = ProgramTemplate::query()->where('program_id', $untouched->id)->sole();

    expect($standard->questions->pluck('id')->all())->toBe([$first->id, ...$meal])
        ->and($standard->applied_question_ids)->toContain(...$meal)
        ->and($standard->updated_at->equalTo($standard->created_at))->toBeTrue()
        ->and($editedTemplate->fresh()->questions->pluck('id')->all())->toBe([$first->id])
        ->and($editedTemplate->fresh()->applied_question_ids)->toBe([$first->id]);
});
