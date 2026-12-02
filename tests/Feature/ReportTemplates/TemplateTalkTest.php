<?php

use App\Actions\ReportTemplates\CommentOnReportTemplate;
use App\Actions\ReportTemplates\DecideReportTemplateChange;
use App\Actions\ReportTemplates\RequestReportTemplateChange;
use App\Enums\ProjectStatus;
use App\Enums\TemplateChangeRequestStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateChangeRequest;
use App\Models\User;
use App\Notifications\ActivityPresenter;
use App\Notifications\RecipientResolver;
use App\Notifications\Recipients\ReportTemplateRecipients;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The "Requests and comments" fold of the report template page (Task 1.6): a
| center manager asks the MEAL Manager for a change (with a reason), the MEAL
| Manager marks it done or declines it (with a reply), and the program
| manager leaves comments. Each step tells the right person.
*/

/**
 * A template whose one proposal names a center manager, with a program
 * manager and the MEAL Manager (a user each).
 *
 * @return array{template: ReportTemplate, centerManager: User, programManager: User, mealManager: User}
 */
function ttkSetup(?User $mealManager = null): array
{
    $cityId = insertHrCity();
    $centerId = insertHrCenter($cityId);
    $responsible = insertHrEmployee($cityId, 'Cora', 'Center');
    $programManagerEmployee = insertHrEmployee(null, 'Pam', 'Programmer');
    $mealManager ??= mealManager();
    $program = Program::factory()->create(['manager_id' => $programManagerEmployee]);

    $template = Activity::withoutRecording(function () use ($cityId, $centerId, $program, $responsible): ReportTemplate {
        $template = ReportTemplate::factory()->confirmed()->create(['city_id' => $cityId, 'program_id' => $program->id, 'center_id' => $centerId]);
        ProposalLocation::query()->whereIn('proposal_id', $template->proposals()->pluck('proposals.id'))->update(['responsible_employee_id' => $responsible, 'status' => ProjectStatus::Active->value]);

        return $template;
    });

    return [
        'template' => $template,
        'centerManager' => userWithRole('Managers', $responsible),
        'programManager' => userWithRole('Managers', $programManagerEmployee),
        'mealManager' => $mealManager,
    ];
}

function ttkPage(User $user, ReportTemplate $template): Testable
{
    return Livewire::actingAs($user)->test('pages::report-templates.show', ['reportTemplate' => $template]);
}

/**
 * Who the activity is sent to.
 *
 * @return list<int>
 */
function ttkRecipients(string $event): array
{
    return app(ReportTemplateRecipients::class)->directUserIds(Activity::query()->where('event', $event)->latest('id')->firstOrFail());
}

test('a center manager asks for a change, the reason is required and the MEAL Manager is told', function () {
    $made = ttkSetup();

    ttkPage($made['centerManager'], $made['template'])
        ->assertSeeHtml('data-test="template-talk"')
        ->set('changeRequestBody', 'Add the school attendance indicator')
        ->call('sendChangeRequest')
        ->assertHasErrors(['changeRequestReason']);

    expect(ReportTemplateChangeRequest::query()->count())->toBe(0);

    ttkPage($made['centerManager'], $made['template'])
        ->set('changeRequestBody', 'Add the school attendance indicator')
        ->set('changeRequestReason', 'The donor asked for it')
        ->call('sendChangeRequest')
        ->assertHasNoErrors()
        ->assertSet('changeRequestBody', '')
        ->assertSee('Add the school attendance indicator')
        ->assertSee('The donor asked for it');

    $request = ReportTemplateChangeRequest::query()->firstOrFail();

    expect($request->status)->toBe(TemplateChangeRequestStatus::Open)
        ->and($request->requested_by)->toBe($made['centerManager']->id)
        ->and(ttkRecipients('report_template.change_requested'))->toBe([$made['mealManager']->id]);

    $activity = Activity::query()->where('event', 'report_template.change_requested')->firstOrFail();

    foreach (['en' => 'asked for a change', 'ar' => 'طلب'] as $locale => $needle) {
        $sentence = app(ActivityPresenter::class)->sentence($activity, $locale);

        expect($sentence)->toContain($needle)->toContain('Add the school attendance indicator')->not->toMatch('/:[a-z_]{2,}/')->not->toStartWith('notifications.');
    }
});

test('the MEAL Manager marks a request done and the requester is told', function () {
    $made = ttkSetup();
    $request = ReportTemplateChangeRequest::factory()->create(['report_template_id' => $made['template']->id, 'requested_by' => $made['centerManager']->id]);

    ttkPage($made['mealManager'], $made['template'])
        ->call('markChangeDone', $request->id)
        ->assertHasNoErrors();

    $request->refresh();

    expect($request->status)->toBe(TemplateChangeRequestStatus::Done)
        ->and($request->decided_by)->toBe($made['mealManager']->id)
        ->and($request->decided_at)->not->toBeNull()
        ->and(ttkRecipients('report_template.change_decided'))->toBe([$made['centerManager']->id]);

    $activity = Activity::query()->where('event', 'report_template.change_decided')->firstOrFail();

    foreach (['en' => 'Done', 'ar' => 'تم'] as $locale => $needle) {
        $sentence = app(ActivityPresenter::class)->sentence($activity, $locale);

        expect($sentence)->toContain($needle)->not->toMatch('/:[a-z_]{2,}/')->not->toStartWith('notifications.');
    }
});

test('declining needs a reply, then the reply is kept and the requester is told', function () {
    $made = ttkSetup();
    $request = ReportTemplateChangeRequest::factory()->create(['report_template_id' => $made['template']->id, 'requested_by' => $made['centerManager']->id]);

    ttkPage($made['mealManager'], $made['template'])
        ->call('declineChange', $request->id)
        ->assertHasErrors(['changeReplies.'.$request->id]);

    expect($request->fresh()->status)->toBe(TemplateChangeRequestStatus::Open);

    ttkPage($made['mealManager'], $made['template'])
        ->set('changeReplies.'.$request->id, 'The program template already covers it')
        ->call('declineChange', $request->id)
        ->assertHasNoErrors()
        ->assertSee('The program template already covers it');

    expect($request->fresh()->status)->toBe(TemplateChangeRequestStatus::Declined)
        ->and($request->fresh()->reply)->toBe('The program template already covers it')
        ->and(ttkRecipients('report_template.change_decided'))->toBe([$made['centerManager']->id]);
});

test('a decided request cannot be decided again and only the MEAL Manager decides', function () {
    $made = ttkSetup();
    $request = ReportTemplateChangeRequest::factory()->create(['report_template_id' => $made['template']->id, 'requested_by' => $made['centerManager']->id]);

    expect(fn () => app(DecideReportTemplateChange::class)->handle($request, $made['programManager'], TemplateChangeRequestStatus::Done, null))
        ->toThrow(AuthorizationException::class);

    app(DecideReportTemplateChange::class)->handle($request, $made['mealManager'], TemplateChangeRequestStatus::Done, null);

    expect(fn () => app(DecideReportTemplateChange::class)->handle($request->fresh(), $made['mealManager'], TemplateChangeRequestStatus::Declined, 'Too late'))
        ->toThrow(ValidationException::class)
        ->and($request->fresh()->status)->toBe(TemplateChangeRequestStatus::Done);
});

test('a program manager comments and the MEAL Manager is told', function () {
    $made = ttkSetup();

    ttkPage($made['programManager'], $made['template'])
        ->call('sendComment')
        ->assertHasErrors(['commentBody'])
        ->set('commentBody', 'Please keep the monthly question short')
        ->call('sendComment')
        ->assertHasNoErrors()
        ->assertSet('commentBody', '')
        ->assertSee('Please keep the monthly question short');

    expect($made['template']->comments()->count())->toBe(1)
        ->and(ttkRecipients('report_template.commented'))->toContain($made['mealManager']->id)
        ->and(ttkRecipients('report_template.commented'))->not->toContain($made['programManager']->id);

    $activity = Activity::query()->where('event', 'report_template.commented')->firstOrFail();

    foreach (['en' => 'commented', 'ar' => 'علّق'] as $locale => $needle) {
        $sentence = app(ActivityPresenter::class)->sentence($activity, $locale);

        expect($sentence)->toContain($needle)->toContain('Please keep the monthly question short')->not->toMatch('/:[a-z_]{2,}/')->not->toStartWith('notifications.');
    }
});

test('a MEAL officer can neither ask for a change nor comment', function () {
    $made = ttkSetup();
    $officer = userWithRole('MEAL', insertHrEmployee($made['template']->city_id));
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($made['template']->city_id)->create(['employee_id' => $officer->employee_id]));

    ttkPage($officer, $made['template'])->assertOk()
        ->assertDontSeeHtml('data-test="template-request-form"')
        ->assertDontSeeHtml('data-test="template-comment-form"');

    ttkPage($officer, $made['template'])->set('changeRequestBody', 'x')->set('changeRequestReason', 'y')->call('sendChangeRequest')->assertForbidden();
    ttkPage($officer, $made['template'])->set('commentBody', 'x')->call('sendComment')->assertForbidden();

    expect(fn () => app(RequestReportTemplateChange::class)->handle($made['template'], $officer, 'x', 'y'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CommentOnReportTemplate::class)->handle($made['template'], $officer, 'x'))->toThrow(AuthorizationException::class)
        ->and(ReportTemplateChangeRequest::query()->count())->toBe(0)
        ->and($made['template']->comments()->count())->toBe(0);
});

test('a request of another template is not reachable through this page', function () {
    $made = ttkSetup();
    $other = ttkSetup($made['mealManager']);
    $foreign = ReportTemplateChangeRequest::factory()->create(['report_template_id' => $other['template']->id, 'requested_by' => $other['centerManager']->id]);

    ttkPage($made['mealManager'], $made['template'])->call('markChangeDone', $foreign->id)->assertNotFound();

    expect($foreign->fresh()->status)->toBe(TemplateChangeRequestStatus::Open);
});

test('a change request and its decision each resolve to one side only, never the program manager', function () {
    $made = ttkSetup();
    $resolved = fn (string $event): array => array_keys(app(RecipientResolver::class)
        ->resolve(Activity::query()->where('event', $event)->latest('id')->firstOrFail())->priorities);

    $this->actingAs($made['centerManager']);
    $request = app(RequestReportTemplateChange::class)->handle($made['template'], $made['centerManager'], 'Add the school attendance indicator', 'The donor asked for it');

    $this->actingAs($made['mealManager']);
    app(DecideReportTemplateChange::class)->handle($request, $made['mealManager'], TemplateChangeRequestStatus::Done, null);

    expect($resolved('report_template.change_requested'))->toBe([$made['mealManager']->id])
        ->and($resolved('report_template.change_decided'))->toBe([$made['centerManager']->id])
        ->and([...$resolved('report_template.change_requested'), ...$resolved('report_template.change_decided')])->not->toContain($made['programManager']->id);
});

test('a template change reaches its own list, not a MEAL officer of another governorate or the General Manager', function () {
    $made = ttkSetup();
    $otherOfficer = userWithRole('MEAL', insertHrEmployee(insertHrCity('Elsewhere')));
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity(insertHrCity('Far away'))->create(['employee_id' => $otherOfficer->employee_id]));
    $generalManager = userWithRole('General Manager', insertHrEmployee());

    $this->actingAs($made['mealManager']);
    $activity = $made['template']->recordActivity('report_template.changed', properties: ['change' => 'line']);

    $recipients = array_keys(app(RecipientResolver::class)->resolve($activity)->priorities);

    expect($recipients)->toContain($made['centerManager']->id)
        ->not->toContain($otherOfficer->id)
        ->not->toContain($generalManager->id);
});
