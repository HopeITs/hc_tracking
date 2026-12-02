<?php

use App\Actions\ReportTemplates\ConfirmReportTemplate;
use App\Actions\ReportTemplates\SaveReportTemplateFillers;
use App\Enums\ProjectStatus;
use App\Models\Activity;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateFiller;
use App\Models\User;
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
        ->set('mainFillerId', (string) $main->id)
        ->call('addFillerRow')
        ->set('otherFillerIds.0', (string) $second->id)
        ->call('saveFillers')
        ->assertHasNoErrors();

    $template = $made['template']->fresh();

    expect($template->mainFiller()?->id)->toBe($main->id)
        ->and(TemplateDirectory::fillersOf($template)->modelKeys())->toBe([$main->id, $second->id])
        ->and(TemplateDirectory::notifiablesOf($template)->modelKeys())->toContain($main->id, $second->id);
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

    ttfPage($made['centerManager'], $made['template'])->set('mainFillerId', (string) $user->id)->call('saveFillers')->assertForbidden();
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
