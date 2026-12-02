<?php

use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Notifications\Recipients\ReportTemplateRecipients;
use App\Support\Reporting\TemplateDirectory;

/*
| Who sees, fills and hears about a report template (Task 1.1): found by
| place and proposals, never through project_id.
*/

/**
 * A template at city × program × center whose one proposal names the
 * responsible as its center manager.
 *
 * @return array{template: ReportTemplate, cityId: int, program: Program, centerId: int, responsible: int}
 */
function tdTemplate(?int $programManager = null): array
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

    return ['template' => $template, 'cityId' => $cityId, 'program' => $program, 'centerId' => $centerId, 'responsible' => $responsible];
}

function tdVisibleIds(User $user): array
{
    return TemplateDirectory::visibleTo($user)->pluck('id')->all();
}

test('the MEAL Manager, the General Manager and both Public Relations roles see every template', function () {
    $one = tdTemplate()['template'];
    $two = tdTemplate()['template'];
    $managerEmployee = holdMealManagerSlot();

    foreach ([userWithRole('MEAL', $managerEmployee), userWithRole('General Manager'), userWithRole('Public Relations Manager'), userWithRole('Public Relations')] as $user) {
        expect(tdVisibleIds($user))->toContain($one->id, $two->id);
    }
});

test('a MEAL officer sees the templates of the places they cover and no others', function () {
    holdMealManagerSlot();
    $covered = tdTemplate();
    $other = tdTemplate();
    $officer = userWithRole('MEAL', insertHrEmployee());
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($covered['cityId'])->create(['employee_id' => $officer->employee_id]));

    expect(tdVisibleIds($officer))->toBe([$covered['template']->id])
        ->and(tdVisibleIds($officer))->not->toContain($other['template']->id);
});

test('a center manager sees the templates at the place they are the location responsible of', function () {
    $mine = tdTemplate();
    $other = tdTemplate();
    $manager = userWithRole('Managers', $mine['responsible']);

    expect(tdVisibleIds($manager))->toBe([$mine['template']->id]);
});

test('a program manager sees the templates of their program', function () {
    $employeeId = insertHrEmployee();
    $mine = tdTemplate($employeeId);
    tdTemplate();
    $manager = userWithRole('Managers', $employeeId);

    expect(tdVisibleIds($manager))->toBe([$mine['template']->id]);
});

test('a user with no role and no place sees nothing', function () {
    tdTemplate();
    $nobody = Activity::withoutRecording(fn () => User::factory()->create(['employee_id' => insertHrEmployee()]));

    expect(tdVisibleIds($nobody))->toBe([]);
});

test('the fillers of a template are the location responsibles at its place', function () {
    $place = tdTemplate();
    $filler = userWithRole('Team Member', $place['responsible']);
    userWithRole('Team Member', insertHrEmployee());

    expect(TemplateDirectory::fillersOf($place['template'])->modelKeys())->toBe([$filler->id]);
});

test('the people told about a template are the Q7 list, each once, the center manager first', function () {
    $mealManagerEmployee = holdMealManagerSlot();
    $programManagerEmployee = insertHrEmployee();
    $place = tdTemplate($programManagerEmployee);

    $extraEmployee = insertHrEmployee();
    Activity::withoutRecording(function () use ($place, $extraEmployee): void {
        $row = ProposalLocation::factory()->complete()->create([
            'city_id' => $place['cityId'], 'program_id' => $place['program']->id, 'responsible_employee_id' => $extraEmployee,
        ]);
        $row->centers()->create(['center_id' => $place['centerId']]);
        $place['template']->proposals()->attach($row->proposal_id, ['joined_at' => now()]);
    });

    $centerManager = userWithRole('Managers', $place['responsible']);
    $filler = userWithRole('Team Member', $extraEmployee);
    $programManager = userWithRole('Managers', $programManagerEmployee);
    $officerEmployee = insertHrEmployee();
    $officer = userWithRole('MEAL', $officerEmployee);
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($place['cityId'])->create(['employee_id' => $officerEmployee]));
    $mealManager = userWithRole('MEAL', $mealManagerEmployee);
    $publicRelations = userWithRole('Public Relations Manager');
    userWithRole('Public Relations');
    userWithRole('Team Member', insertHrEmployee());

    $ids = TemplateDirectory::notifiablesOf($place['template'])->modelKeys();

    expect($ids)->toHaveCount(6)
        ->and($ids[0])->toBe($centerManager->id)
        ->and($ids)->toEqualCanonicalizing([$centerManager->id, $filler->id, $programManager->id, $officer->id, $mealManager->id, $publicRelations->id]);
});

test('the template page shows the place and a way back to the list, and is refused without report-templates.manage', function () {
    $place = tdTemplate();

    $this->actingAs(userWithRole('Team Member'))->get(route('report-templates.show', $place['template']))->assertForbidden();

    $this->actingAs(userWithRole('MEAL', holdMealManagerSlot()))
        ->get(route('report-templates.show', $place['template']))
        ->assertOk()
        ->assertSee('data-report-template-place', false)
        ->assertSee(route('report-templates.index'), false);
});

test('the confirmed event reaches the people of the template through ReportTemplateRecipients', function () {
    $place = tdTemplate();
    $centerManager = userWithRole('Managers', $place['responsible']);
    $activity = new Activity(['subject_type' => 'report_template', 'subject_id' => $place['template']->id]);

    expect((new ReportTemplateRecipients)->directUserIds($activity))->toContain($centerManager->id);
});

test('a person who is both program manager and MEAL Manager is told once, and plain Public Relations stands in when no manager exists', function () {
    $employeeId = holdMealManagerSlot();
    $place = tdTemplate($employeeId);
    $both = userWithRole('MEAL', $employeeId);
    $pr = userWithRole('Public Relations');

    $ids = TemplateDirectory::notifiablesOf($place['template'])->modelKeys();

    expect($ids)->toEqualCanonicalizing([$both->id, $pr->id]);
});
