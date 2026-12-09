<?php

use App\Actions\ReportTemplates\ConfirmReportTemplate;
use App\Actions\ReportTemplates\SaveReportTemplateFillers;
use App\Actions\ReportTemplates\SetReportTemplateReviewer;
use App\Enums\ProjectStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\ReportTemplateWatcher;
use App\Models\User;
use App\Support\MealCoverage;
use App\Support\Reporting\TemplateDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
| Who fills a report template (Task 1.6): the MEAL Manager picks a main
| person and may add others; they all hear about the template, the main one
| first. With none stored the location responsibles fill it. A field-work
| template cannot be confirmed before its main filler is chosen.
*/

/**
 * A template at a center whose one proposal names a center manager (a user).
 *
 * @return array{template: ReportTemplate, centerManager: User, mealManager: User}
 */
function ttfSetup(bool $fieldWork = false): array
{
    $cityId = insertHrCity();
    $centerId = insertHrCenter($cityId);
    $responsible = insertHrEmployee($cityId, 'Cora', 'Center');
    $mealManager = mealManager();
    $program = Program::factory()->create();

    $template = Activity::withoutRecording(function () use ($cityId, $centerId, $program, $responsible, $fieldWork): ReportTemplate {
        $template = ReportTemplate::factory()->create([
            'city_id' => $cityId, 'program_id' => $program->id,
            'center_id' => $fieldWork ? null : $centerId, 'city_wide' => $fieldWork,
        ]);
        ProposalLocation::query()->whereIn('proposal_id', $template->proposals()->pluck('proposals.id'))->update([
            'responsible_employee_id' => $responsible, 'status' => ProjectStatus::Active->value, 'city_wide' => $fieldWork,
        ]);

        return $template;
    });

    return ['template' => $template, 'centerManager' => userWithRole('Managers', $responsible), 'mealManager' => $mealManager];
}

/**
 * A user who may be a filler: Media Team holds reports.create and reports.update.
 */
function ttfUser(string $role = 'Media Team'): User
{
    return userWithRole($role, insertHrEmployee());
}

function ttfPage(User $user, ReportTemplate $template): Testable
{
    return Livewire::actingAs($user)->test('pages::report-templates.show', ['reportTemplate' => $template]);
}

test('with no stored fillers the location responsibles fill the report', function () {
    $made = ttfSetup();

    expect(TemplateDirectory::fillersOf($made['template'])->modelKeys())->toBe([$made['centerManager']->id])
        ->and($made['template']->mainFiller())->toBeNull();
});

test('a new template starts with the location responsible as its main filler', function () {
    $made = ttfSetup();

    app(SaveReportTemplateFillers::class)->seedDefault($made['template']);

    expect($made['template']->mainFiller()?->id)->toBe($made['centerManager']->id)
        ->and($made['template']->fillers()->count())->toBe(1);
});

test('the MEAL Manager picks a main filler and another one, and both hear about the next confirmation', function () {
    $made = ttfSetup();
    $main = ttfUser();
    $second = ttfUser();

    ttfPage($made['mealManager'], $made['template'])
        ->assertSeeHtml('data-test="template-fillers"')
        ->assertDontSeeHtml('data-test="template-fillers-form"')
        ->call('editTemplateSection', 'fillers')
        ->assertSeeHtml('data-test="template-fillers-form"')
        ->set('mainFillerId', (string) $main->id)
        ->call('addFillerRow')
        ->set('otherFillerIds.0', (string) $second->id)
        ->call('askSaveTemplateSection')
        ->assertSet('showTemplateSaveModal', true)
        ->assertSee('Main person (presses Send): '.$main->name)
        ->assertSee('Also fills it: '.$second->name)
        ->assertSee('This save tells nobody.')
        ->call('confirmTemplateSave')
        ->assertHasNoErrors()
        ->assertSet('editingTemplateSection', '')
        ->assertDontSeeHtml('data-test="template-fillers-form"');

    $template = $made['template']->fresh();

    expect($template->mainFiller()?->id)->toBe($main->id)
        ->and(TemplateDirectory::fillersOf($template)->modelKeys())->toBe([$main->id, $second->id])
        ->and(TemplateDirectory::notifiablesOf($template)->modelKeys())->toContain($main->id, $second->id);
});

test('another person who cannot fill the report is refused under their own select, not the main one', function () {
    $made = ttfSetup();
    $main = ttfUser();
    $second = ttfUser();
    $reader = ttfUser('Team Member');

    ttfPage($made['mealManager'], $made['template'])
        ->call('editTemplateSection', 'fillers')
        ->set('mainFillerId', (string) $main->id)
        ->call('addFillerRow')
        ->call('addFillerRow')
        ->set('otherFillerIds', [(string) $second->id, (string) $reader->id])
        ->call('askSaveTemplateSection')
        ->call('confirmTemplateSave')
        ->assertHasErrors(['otherFillerIds.1' => __('template_talk.fillers.unknown_user')])
        ->assertHasNoErrors('mainFillerId');

    expect($made['template']->fresh()->mainFiller()?->id)->not->toBe($main->id);
});

test('the fillers form asks for a main person before any dialog, and Cancel puts the stored list back', function () {
    $made = ttfSetup();
    $stored = ttfUser();
    $this->actingAs($made['mealManager']);
    app(SaveReportTemplateFillers::class)->handle($made['template'], $stored->id, []);

    ttfPage($made['mealManager'], $made['template'])
        ->call('editTemplateSection', 'fillers')
        ->set('mainFillerId', '')
        ->call('askSaveTemplateSection')
        ->assertHasErrors('mainFillerId')
        ->assertSet('showTemplateSaveModal', false)
        ->call('cancelTemplateSection')
        ->assertSet('mainFillerId', (string) $stored->id)
        ->assertSet('editingTemplateSection', '');

    expect($made['template']->fresh()->mainFiller()?->id)->toBe($stored->id);
});

test('saving again replaces the list and a removed person leaves it', function () {
    $made = ttfSetup();
    [$one, $two, $three] = [ttfUser(), ttfUser(), ttfUser()];
    $save = app(SaveReportTemplateFillers::class);
    $this->actingAs($made['mealManager']);

    $save->handle($made['template'], $one->id, [$two->id]);
    $save->handle($made['template'], $three->id, [$two->id]);

    $rows = ReportTemplateFiller::query()->where('report_template_id', $made['template']->id)->orderBy('user_id')->get();

    expect($rows->pluck('user_id')->all())->toBe([$two->id, $three->id])
        ->and($rows->firstWhere('user_id', $three->id)->is_main)->toBeTrue()
        ->and($rows->firstWhere('user_id', $two->id)->is_main)->toBeFalse();
});

test('the main person is required, others are real users and the main person is not repeated', function () {
    $made = ttfSetup();
    $user = ttfUser();
    $save = app(SaveReportTemplateFillers::class);
    $this->actingAs($made['mealManager']);

    expect(fn () => $save->handle($made['template'], 0, []))->toThrow(ValidationException::class)
        ->and(fn () => $save->handle($made['template'], $user->id, [999999]))->toThrow(ValidationException::class);

    $save->handle($made['template'], $user->id, [$user->id, $user->id]);

    expect($made['template']->fillers()->count())->toBe(1);
});

test('a user without an employee or with an inactive HR account cannot be a filler', function () {
    $made = ttfSetup();
    $this->actingAs($made['mealManager']);
    $good = ttfUser();
    $noEmployee = userWithRole('Team Member');
    $noEmployee->forceFill(['employee_id' => null])->save();
    $inactiveEmployee = insertHrEmployee(isActive: false);
    $inactive = userWithRole('Team Member', $inactiveEmployee);
    $inactive->forceFill(['hr_user_id' => insertHrUser($inactiveEmployee, 'gone@example.test')])->save();
    $save = app(SaveReportTemplateFillers::class);

    foreach ([$noEmployee, $inactive] as $bad) {
        expect(fn () => $save->handle($made['template'], $bad->id, []))->toThrow(ValidationException::class)
            ->and(fn () => $save->handle($made['template'], $good->id, [$bad->id]))->toThrow(ValidationException::class);
    }

    expect($made['template']->fillers()->count())->toBe(0);

    $options = collect(ttfPage($made['mealManager'], $made['template'])->instance()->fillerOptions)->pluck('id');

    expect($options)->toContain($good->id)->not->toContain($noEmployee->id)->not->toContain($inactive->id);
});

test('only people who may create and update reports can be picked as fillers', function () {
    $made = ttfSetup();
    $this->actingAs($made['mealManager']);
    $writer = ttfUser();
    $readers = [ttfUser('Team Member'), ttfUser('Financial')];
    $save = app(SaveReportTemplateFillers::class);

    foreach ($readers as $reader) {
        expect(fn () => $save->handle($made['template'], $reader->id, []))->toThrow(ValidationException::class)
            ->and(fn () => $save->handle($made['template'], $writer->id, [$reader->id]))->toThrow(ValidationException::class);
    }

    expect($made['template']->fillers()->count())->toBe(0);

    $options = collect(ttfPage($made['mealManager'], $made['template'])->instance()->fillerOptions)->pluck('id');

    expect($options)->toContain($writer->id)->not->toContain($readers[0]->id)->not->toContain($readers[1]->id);
});

test('a new template does not start with a location responsible who cannot write reports', function () {
    $made = ttfSetup();
    Activity::withoutRecording(fn () => $made['centerManager']->syncRoles(['Team Member']));
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    app(SaveReportTemplateFillers::class)->seedDefault($made['template']->fresh());

    expect($made['template']->fillers()->count())->toBe(0);
});

test('a Media Team filler opens the template page read-only without report-templates.view', function () {
    $made = ttfSetup();
    $filler = ttfUser('Media Team');
    $outsider = ttfUser('Media Team');
    $this->actingAs($made['mealManager']);
    app(SaveReportTemplateFillers::class)->handle($made['template'], $filler->id, []);

    expect($filler->can('report-templates.view'))->toBeFalse()
        ->and($filler->can('view', $made['template']))->toBeTrue()
        ->and($filler->can('manage', $made['template']))->toBeFalse();

    $this->actingAs($filler)->get(route('report-templates.show', $made['template']))->assertOk();
    $this->actingAs($outsider)->get(route('report-templates.show', $made['template']))->assertForbidden();

    ttfPage($filler, $made['template'])->assertDontSeeHtml('data-test="template-fillers-form"');
});

test('only the MEAL Manager edits the fillers, everyone else reads them', function () {
    $made = ttfSetup();
    $user = ttfUser();

    $this->actingAs($made['centerManager']);

    expect(fn () => app(SaveReportTemplateFillers::class)->handle($made['template'], $user->id, []))
        ->toThrow(AuthorizationException::class)
        ->and(ReportTemplateFiller::query()->count())->toBe(0);

    ttfPage($made['centerManager'], $made['template'])
        ->assertSeeHtml('data-test="template-fillers"')
        ->assertDontSeeHtml('data-test="template-fillers-form"');

    ttfPage($made['centerManager'], $made['template'])->call('editTemplateSection', 'fillers')->assertForbidden();
    ttfPage($made['centerManager'], $made['template'])->set('mainFillerId', (string) $user->id)->call('askSaveTemplateSection')->assertForbidden();
    ttfPage($made['centerManager'], $made['template'])->call('confirmTemplateSave')->assertForbidden();
});

test('a field work template is not confirmed until its main filler is chosen', function () {
    $made = ttfSetup(fieldWork: true);
    $this->actingAs($made['mealManager']);

    $messageOf = function () use ($made): string {
        try {
            app(ConfirmReportTemplate::class)->handle($made['template'], []);
        } catch (ValidationException $exception) {
            return $exception->validator->errors()->first();
        }

        return '';
    };

    expect($messageOf())->toBe('Choose who fills this report first.');

    app(SaveReportTemplateFillers::class)->handle($made['template'], ttfUser()->id, []);

    expect($messageOf())->not->toBe('Choose who fills this report first.');

    app()->setLocale('ar');

    $made['template']->fillers()->delete();

    expect($messageOf())->toBe('اختر من يملأ التقرير أولاً.');
});

test('the MEAL Manager adds a reviewer, a reader and a commenter in one confirmed save', function () {
    $made = ttfSetup();
    $main = ttfUser();
    $reviewer = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Rita', lastNameEn: 'Reviewer'));
    $reader = ttfUser('Public Relations');
    $commenter = ttfUser('Managers');
    $place = $made['template']->place();

    ttfPage($made['mealManager'], $made['template'])
        ->call('editTemplateSection', 'fillers')
        ->assertSeeHtml('data-person-kind="reviews"')
        ->set('mainFillerId', (string) $main->id)
        ->set('reviewerUserId', (string) $reviewer->id)
        ->call('addPersonRow', 'reads')
        ->set('readerIds.0', (string) $reader->id)
        ->call('addPersonRow', 'comments')
        ->set('commenterIds.0', (string) $commenter->id)
        ->call('askSaveTemplateSection')
        ->assertSee('Reviews the reports of this place: '.$reviewer->name)
        ->assertSee('Reads only: '.$reader->name)
        ->assertSee('Comments only: '.$commenter->name)
        ->call('confirmTemplateSave')
        ->assertHasNoErrors()
        ->assertSee('Chosen for this place');

    $template = $made['template']->fresh();

    expect(MealCoverage::responsibleForPlace($place))->toBe($reviewer->employee_id)
        ->and($template->watchers()->pluck('can_comment', 'user_id')->all())->toEqual([$reader->id => false, $commenter->id => true])
        ->and(TemplateDirectory::notifiablesOf($template)->modelKeys())->toContain($reviewer->id, $reader->id, $commenter->id);
});

test('readers and commenters open the template and its reports; only commenters comment', function () {
    $made = ttfSetup();
    $reader = userWithRole('Media Team', insertHrEmployee());
    $commenter = userWithRole('Media Team', insertHrEmployee());
    $stranger = userWithRole('Media Team', insertHrEmployee());
    $reader->revokePermissionTo('reports.view');
    $reader->syncRoles([]);
    $commenter->syncRoles([]);
    $stranger->syncRoles([]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    ReportTemplateWatcher::factory()->create(['report_template_id' => $made['template']->id, 'user_id' => $reader->id]);
    ReportTemplateWatcher::factory()->commenter()->create(['report_template_id' => $made['template']->id, 'user_id' => $commenter->id]);
    $report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => $made['template']->id]));

    expect($reader->can('view', $made['template']))->toBeTrue()
        ->and($reader->can('comment', $made['template']))->toBeFalse()
        ->and($reader->can('view', $report))->toBeTrue()
        ->and($commenter->can('comment', $made['template']))->toBeTrue()
        ->and($stranger->can('view', $made['template']))->toBeFalse()
        ->and($stranger->can('view', $report))->toBeFalse();
});

test('clearing the reviewer gives the place back to the governorate officer', function () {
    $made = ttfSetup();
    $cityOfficer = insertHrEmployee(firstNameEn: 'Olga', lastNameEn: 'Officer');
    userWithRole('MEAL', $cityOfficer);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($made['template']->city_id)->create(['employee_id' => $cityOfficer]));
    $reviewer = userWithRole('MEAL', insertHrEmployee());
    $this->actingAs($made['mealManager']);
    app(SetReportTemplateReviewer::class)->handle($made['template'], $reviewer->id);

    expect(MealCoverage::responsibleForPlace($made['template']->place()))->toBe($reviewer->employee_id);

    ttfPage($made['mealManager'], $made['template'])
        ->call('editTemplateSection', 'fillers')
        ->assertSet('reviewerUserId', (string) $reviewer->id)
        ->set('mainFillerId', (string) ttfUser()->id)
        ->set('reviewerUserId', '')
        ->call('askSaveTemplateSection')
        ->assertSee('The governorate\'s MEAL officer reviews the reports of this place again.')
        ->call('confirmTemplateSave')
        ->assertHasNoErrors();

    expect(MealCoverage::responsibleForPlace($made['template']->place()))->toBe($cityOfficer);
});

test('a reviewer must validate reports and the place must have a center', function () {
    $made = ttfSetup();
    $notReviewer = ttfUser();
    $this->actingAs($made['mealManager']);

    expect(fn () => app(SetReportTemplateReviewer::class)->handle($made['template'], $notReviewer->id))
        ->toThrow(ValidationException::class, 'Choose a person who can validate reports.');

    $made['template']->forceFill(['center_id' => null, 'city_wide' => false])->save();

    expect(fn () => app(SetReportTemplateReviewer::class)->handle($made['template']->fresh(), userWithRole('MEAL', insertHrEmployee())->id))
        ->toThrow(ValidationException::class, 'This place has no center yet');
});
