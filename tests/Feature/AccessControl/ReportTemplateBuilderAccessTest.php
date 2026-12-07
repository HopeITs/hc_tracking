<?php

use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\Program;
use App\Models\ProgramTemplate;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/*
| Who builds, reads, comments on and asks to change a report template (Task
| 1.2): the MEAL Manager builds; everyone else reads their own part.
*/

/**
 * A template at city x program x center whose one proposal names the
 * responsible employee as its center manager.
 *
 * @return array{template: ReportTemplate, cityId: int, program: Program, responsible: int}
 */
function rtaTemplate(?int $programManager = null): array
{
    $cityId = insertHrCity();
    $centerId = insertHrCenter($cityId);
    $responsible = insertHrEmployee($cityId);
    $program = Program::factory()->create(['manager_id' => $programManager]);

    $template = Activity::withoutRecording(function () use ($cityId, $program, $centerId, $responsible): ReportTemplate {
        $template = ReportTemplate::factory()->create(['city_id' => $cityId, 'program_id' => $program->id, 'center_id' => $centerId]);
        ProposalLocation::query()->whereIn('proposal_id', $template->proposals()->pluck('proposals.id'))->update(['responsible_employee_id' => $responsible]);

        return $template;
    });

    return ['template' => $template, 'cityId' => $cityId, 'program' => $program, 'responsible' => $responsible];
}

/**
 * @return array<string, bool> view, manage, comment, requestChange
 */
function rtaAbilities(User $user, ReportTemplate $template): array
{
    $gate = Gate::forUser($user->fresh());

    return collect(['view', 'manage', 'comment', 'requestChange'])
        ->mapWithKeys(fn (string $ability): array => [$ability => $gate->allows($ability, $template)])
        ->all();
}

test('the MEAL Manager builds every template', function () {
    $template = rtaTemplate()['template'];
    $manager = userWithRole('MEAL', holdMealManagerSlot());

    expect(rtaAbilities($manager, $template))->toBe(['view' => true, 'manage' => true, 'comment' => true, 'requestChange' => false]);
});

test('a MEAL officer covering the place reads the template but cannot manage it', function () {
    holdMealManagerSlot();
    $made = rtaTemplate();
    $officer = userWithRole('MEAL', insertHrEmployee());
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($made['cityId'])->create(['employee_id' => $officer->employee_id]));

    expect(rtaAbilities($officer, $made['template']))->toBe(['view' => true, 'manage' => false, 'comment' => false, 'requestChange' => false]);
});

test('a center manager at the place reads the template and may ask for a change', function () {
    $made = rtaTemplate();
    $centerManager = userWithRole('Managers', $made['responsible']);

    expect(rtaAbilities($centerManager, $made['template']))->toBe(['view' => true, 'manage' => false, 'comment' => false, 'requestChange' => true]);
});

test('the program manager reads and comments but cannot manage or ask for a change', function () {
    $programManager = insertHrEmployee();
    $template = rtaTemplate($programManager)['template'];

    expect(rtaAbilities(userWithRole('Managers', $programManager), $template))
        ->toBe(['view' => true, 'manage' => false, 'comment' => true, 'requestChange' => false]);
});

test('the General Manager and Public Relations read every template and see the library but never manage', function (string $role) {
    $template = rtaTemplate()['template'];
    $user = userWithRole($role, insertHrEmployee());

    expect(rtaAbilities($user, $template))->toBe(['view' => true, 'manage' => false, 'comment' => false, 'requestChange' => false])
        ->and(Gate::forUser($user)->allows('viewAny', ProgramTemplate::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('manage', ProgramTemplate::class))->toBeFalse();
})->with(['General Manager', 'Public Relations Manager', 'Public Relations']);

test('a Team Member responsible at the place only reads the template they are told about', function () {
    $made = rtaTemplate();
    $teamMember = userWithRole('Team Member', $made['responsible']);
    $stranger = userWithRole('Team Member', insertHrEmployee());

    expect(rtaAbilities($teamMember, $made['template']))->toBe(['view' => true, 'manage' => false, 'comment' => false, 'requestChange' => false])
        ->and(rtaAbilities($stranger, $made['template']))->toBe(['view' => false, 'manage' => false, 'comment' => false, 'requestChange' => false])
        ->and(Gate::forUser($teamMember)->allows('viewAny', ProgramTemplate::class))->toBeFalse();
});

test('only the MEAL Manager manages program templates and placements', function () {
    $manager = userWithRole('MEAL', holdMealManagerSlot());
    $officer = userWithRole('MEAL', insertHrEmployee());

    expect(Gate::forUser($manager)->allows('manage', ProgramTemplate::class))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('viewAny', ProgramTemplate::class))->toBeTrue()
        ->and(Gate::forUser($officer)->allows('manage', ProgramTemplate::class))->toBeFalse()
        ->and(Gate::forUser($officer)->allows('viewAny', ProgramTemplate::class))->toBeTrue();
});

test('a notified center manager and program manager open the template page and a Team Member does not', function () {
    $programManager = insertHrEmployee();
    $made = rtaTemplate($programManager);
    $template = $made['template'];

    $this->actingAs(userWithRole('Managers', $made['responsible']))
        ->get(route('report-templates.show', $template))->assertOk();
    $this->actingAs(userWithRole('Managers', $programManager))
        ->get(route('report-templates.show', $template))->assertOk();
    $this->actingAs(userWithRole('Team Member', insertHrEmployee()))
        ->get(route('report-templates.show', $template))->assertForbidden();
});
