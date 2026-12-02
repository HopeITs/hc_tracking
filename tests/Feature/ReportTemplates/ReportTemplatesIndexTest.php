<?php

use App\Enums\ReportTemplateLineStatus;
use App\Enums\TemplateChangeRequestStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateChangeRequest;
use App\Models\ReportTemplateFiller;
use App\Models\ReportTemplateLine;
use App\Models\User;
use App\Support\Reporting\ReportPlace;
use Livewire\Livewire;

/*
| The Report templates list (Task 1.3): the MEAL Manager's home for the
| builder, read-only for everyone else who may see a template.
*/

/**
 * A template at its own city, program and center, carried by one named
 * proposal.
 *
 * @param  list<ReportTemplateLineStatus>  $lineStatuses
 * @return array{template: ReportTemplate, cityId: int, program: Program, centerId: int}
 */
function rtiTemplate(string $proposalName, string $city = 'Aleppo', string $program = 'Education', string $center = 'Hope Center', bool $confirmed = false, array $lineStatuses = []): array
{
    $cityId = insertHrCity($city, $city.' ar');
    $centerId = insertHrCenter($cityId, $center, $center.' ar');
    $programModel = Program::factory()->create(['name_en' => $program, 'name_ar' => $program.' ar']);

    $template = Activity::withoutRecording(function () use ($proposalName, $cityId, $centerId, $programModel, $confirmed, $lineStatuses): ReportTemplate {
        $proposal = Proposal::factory()->create(['name' => $proposalName]);
        $template = ReportTemplate::factory()
            ->when($confirmed, fn ($factory) => $factory->confirmed())
            ->forPlace(new ReportPlace($cityId, $programModel->id, $centerId, false), $proposal)
            ->create();

        foreach ($lineStatuses as $status) {
            $target = PlanIndicator::factory()->forProposal($proposal)->create();
            ReportTemplateLine::factory()
                ->when($status === ReportTemplateLineStatus::Confirmed, fn ($factory) => $factory->confirmed())
                ->create(['report_template_id' => $template->id, 'plan_indicator_id' => $target->id]);
        }

        return $template;
    });

    return ['template' => $template, 'cityId' => $cityId, 'program' => $programModel, 'centerId' => $centerId];
}

test('the MEAL Manager sees four stat buttons with their counts', function () {
    rtiTemplate('Fresh One');
    rtiTemplate('Fresh Two');
    rtiTemplate('Growing', confirmed: true, lineStatuses: [ReportTemplateLineStatus::Confirmed, ReportTemplateLineStatus::Pending]);

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->assertSeeHtml('data-test="queue-tab-placement"')
        ->assertSeeHtml('data-test="queue-tab-pending"')
        ->assertSeeHtml('data-test="queue-tab-lines"')
        ->assertSeeHtml('data-test="queue-tab-changes"')
        ->assertSee('New report template');

    expect($page->instance()->focusCounts)->toBe(['pending' => 2, 'lines' => 1, 'placement' => 0, 'changes' => 0, 'total' => 3]);
});

test('a MEAL officer sees only the covered places, read-only', function () {
    holdMealManagerSlot();
    $covered = rtiTemplate('Covered Proposal');
    rtiTemplate('Other Proposal', city: 'Homs');
    $officer = userWithRole('MEAL', insertHrEmployee());
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($covered['cityId'])->create(['employee_id' => $officer->employee_id]));

    $this->actingAs($officer)->get(route('report-templates.index'))
        ->assertOk()
        ->assertSee('Covered Proposal')
        ->assertDontSee('Other Proposal')
        ->assertDontSeeHtml('data-test="queue-tab-pending"')
        ->assertDontSeeHtml('data-test="queue-tab-placement"')
        ->assertDontSee('New report template')
        ->assertSee(route('report-templates.show', $covered['template']), false);
});

test('search, governorate and program filters narrow the cards', function () {
    $aleppo = rtiTemplate('Winter WASH', city: 'Aleppo', program: 'Education');
    rtiTemplate('Spring Hygiene', city: 'Homs', program: 'Health');

    Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->assertSee('Winter WASH')->assertSee('Spring Hygiene')
        ->set('search', 'hygiene')
        ->assertSee('Spring Hygiene')->assertDontSee('Winter WASH')
        ->set('search', '')
        ->set('city', (string) $aleppo['cityId'])
        ->assertSee('Winter WASH')->assertDontSee('Spring Hygiene')
        ->set('city', '')
        ->set('program', (string) $aleppo['program']->id)
        ->assertSee('Winter WASH')->assertDontSee('Spring Hygiene');
});

test('grouping renders one heading per group', function (string $groupBy, array $headings) {
    rtiTemplate('Winter WASH', city: 'Aleppo', program: 'Education', center: 'North Center');
    rtiTemplate('Spring Hygiene', city: 'Homs', program: 'Health', center: 'South Center');

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index')->set('groupBy', $groupBy);

    foreach ($headings as $heading) {
        $page->assertSeeHtml('data-group-heading="'.$heading.'"');
    }

    $page->assertSeeHtml('data-group-count="'.count($headings).'"');
})->with([
    'proposal' => ['proposal', ['Winter WASH', 'Spring Hygiene']],
    'governorate' => ['governorate', ['Aleppo', 'Homs']],
    'center' => ['center', ['North Center', 'South Center']],
    'program' => ['program', ['Education', 'Health']],
]);

test('each card links to its template page', function () {
    $made = rtiTemplate('Winter WASH');

    Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->assertSeeHtml('href="'.route('report-templates.show', $made['template']).'"');
});

test('the page is refused without report-templates.view', function () {
    $this->actingAs(userWithRole('Team Member'))->get(route('report-templates.index'))->assertForbidden();
});

test('the page is named Report templates in both languages', function () {
    $manager = mealManager();
    $this->actingAs($manager)->get(route('report-templates.index'))->assertOk()->assertSee('Report templates');

    $manager->forceFill(['locale' => 'ar'])->save();
    $this->actingAs($manager->fresh())->get(route('report-templates.index'))->assertOk()->assertSee('قوالب التقارير');
});

test('the change requests focus shows an empty state when none are open', function () {
    rtiTemplate('Alpha proposal');

    Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->call('setFocus', 'changes')
        ->assertSeeHtml('data-test="changes-empty"')
        ->assertSeeText(__('report_templates.index.changes_empty'));
});

test('the change requests stat counts the open requests of every template, not the decided ones', function () {
    $one = rtiTemplate('Alpha proposal')['template'];
    $two = rtiTemplate('Beta proposal', 'Homs')['template'];
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $one->id]);
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $two->id]);
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $two->id, 'status' => TemplateChangeRequestStatus::Done->value]);

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index');

    expect($page->instance()->focusCounts['changes'])->toBe(2);
});

test('the change requests focus lists the cards with open requests and links them to the talk', function () {
    $one = rtiTemplate('Alpha proposal')['template'];
    $two = rtiTemplate('Beta proposal', 'Homs')['template'];
    rtiTemplate('Gamma proposal', 'Idlib');
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $one->id]);
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $two->id]);
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $two->id, 'status' => TemplateChangeRequestStatus::Done->value]);

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->call('setFocus', 'changes')
        ->assertDontSeeHtml('data-test="changes-empty"')
        ->assertSeeHtml('data-template-card="'.$one->id.'"')
        ->assertSeeHtml('data-template-card="'.$two->id.'"')
        ->assertDontSee('Gamma proposal')
        ->assertSeeHtml('href="'.route('report-templates.show', $one).'#talk"');

    expect($page->instance()->visibleRows)->toHaveCount(2);
});

test('the change requests count follows the governorate filter', function () {
    $aleppo = rtiTemplate('Alpha proposal', 'Aleppo');
    $homs = rtiTemplate('Beta proposal', 'Homs')['template'];
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $aleppo['template']->id]);
    ReportTemplateChangeRequest::factory()->create(['report_template_id' => $homs->id]);

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->set('city', (string) $aleppo['cityId']);

    expect($page->instance()->focusCounts['changes'])->toBe(1);
});

test('a card with no center links its proposal by slug', function () {
    $cityId = insertHrCity('Aleppo', 'Aleppo ar');
    $program = Program::factory()->create(['name_en' => 'Education', 'name_ar' => 'Education ar']);
    $proposal = Activity::withoutRecording(function () use ($cityId, $program): Proposal {
        $proposal = Proposal::factory()->create(['name' => 'Unplaced proposal']);
        ReportTemplate::factory()->forPlace(new ReportPlace($cityId, $program->id, null, false), $proposal)->create();

        return $proposal;
    });
    $manager = mealManager();
    $manager->givePermissionTo('proposals.update');

    Livewire::actingAs($manager)->test('pages::report-templates.index')
        ->assertSeeHtml('data-center-unset')
        ->assertSeeHtml('href="'.route('proposals.show', $proposal).'"');

    expect(route('proposals.show', $proposal))->toContain((string) $proposal->slug);
});

test('fills it names the stored fillers, main first, and search finds them', function () {
    $made = rtiTemplate('Winter WASH');
    rtiTemplate('Spring Hygiene', city: 'Homs');
    $main = User::factory()->create(['name' => 'Nadia Mainfiller']);
    $other = User::factory()->create(['name' => 'Omar Helper']);
    ReportTemplateFiller::factory()->create(['report_template_id' => $made['template']->id, 'user_id' => $other->id]);
    ReportTemplateFiller::factory()->main()->create(['report_template_id' => $made['template']->id, 'user_id' => $main->id]);

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index');

    $row = collect($page->instance()->rows)->firstWhere('id', $made['template']->id);
    expect($row['fillers'])->toBe('Nadia Mainfiller, Omar Helper');

    $page->set('search', 'mainfiller')
        ->assertSee('Winter WASH')
        ->assertDontSee('Spring Hygiene');
});
