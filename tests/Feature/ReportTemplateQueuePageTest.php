<?php

use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateLineStatus;
use App\Models\Activity;
use App\Models\MealCoverageAssignment;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplatePlacement;
use App\Models\User;
use App\Support\Reporting\PlaceBridge;
use App\Support\Reporting\ReportPlace;
use App\Support\ReportTemplatePrefiller;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| MEAL's "Templates to confirm" queue (contracts.md §12.4, T33 slice 3): the
| pending templates, and confirmed templates with pending lines, of the
| places the user covers; every place for the MEAL Manager slot holder.
*/

/**
 * A template at the place of a new funded and accepted row (Y-18: the place is the row;
 * the queue names it by its program), with one line per given status, each
 * for a target of the named proposal on that row.
 *
 * @param  list<ReportTemplateLineStatus>  $lineStatuses
 * @param  array<string, mixed>  $rowAttributes  passed to placeRowFrom()
 */
function rtqTemplate(string $placeName, bool $confirmed = false, array $lineStatuses = [ReportTemplateLineStatus::Pending], string $proposalName = 'Winter WASH', array $rowAttributes = []): ReportTemplate
{
    return Activity::withoutRecording(function () use ($placeName, $confirmed, $lineStatuses, $proposalName, $rowAttributes): ReportTemplate {
        $proposal = Proposal::factory()->running()->create(['name' => $proposalName]);
        $row = placeRowFrom(['program_id' => Program::factory()->create(['name_en' => $placeName])->id, ...$rowAttributes], 'approved', $proposal);
        $template = ReportTemplate::factory()
            ->when($confirmed, fn ($factory) => $factory->confirmed())
            ->forPlace($row->place(), $proposal)
            ->create();

        foreach ($lineStatuses as $status) {
            $target = PlanIndicator::factory()->forProposal($proposal)->create(['proposal_location_id' => $row->id]);

            ReportTemplateLine::factory()
                ->when($status === ReportTemplateLineStatus::Confirmed, fn ($factory) => $factory->confirmed())
                ->when($status === ReportTemplateLineStatus::Retired, fn ($factory) => $factory->retired())
                ->create(['report_template_id' => $template->id, 'plan_indicator_id' => $target->id]);
        }

        return $template;
    });
}

/**
 * The text of the queue's cards only: a program name also sits in the
 * Program filter, so a name on the whole page says nothing about the cards.
 */
function rtqRowsText(Testable $page): string
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$page->html());
    $titles = [];

    foreach ((new DOMXPath($document))->query('//a[@data-queue-open]') as $anchor) {
        $titles[] = trim((string) preg_replace('/\s+/', ' ', $anchor->textContent));
    }

    return implode(' | ', $titles);
}

/**
 * The row a queued template opens (its proposal's row at its place).
 */
function rtqRow(ReportTemplate $template): ProposalLocation
{
    return app(PlaceBridge::class)->rowFor($template);
}

test('the queue is refused without report-templates.view', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get(route('report-templates.index'))
        ->assertForbidden();
});

test('a responsible MEAL officer sees only the pending templates of the projects they cover', function () {
    holdMealManagerSlot();
    $officer = userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Nour'));
    $covered = rtqTemplate('Aleppo Literacy');
    rtqTemplate('Homs Nutrition');
    // The template reaches its row by its place, so the row goes city-wide
    // with it.
    $carrier = rtqRow($covered);
    $covered->forceFill(['center_id' => null, 'city_wide' => true])->save();
    $carrier->centers()->delete();
    $carrier->forceFill(['city_wide' => true])->save();
    $place = $covered->place();
    DB::table('meal_coverages')->insert([
        'scope_type' => 'place',
        'scope_key' => 'place:'.$place->key(),
        'city_id' => $place->cityId,
        'program_id' => $place->programId,
        'city_wide' => true,
        'employee_id' => $officer->employee_id,
    ]);

    $this->actingAs($officer)
        ->get(route('report-templates.index'))
        ->assertOk()
        ->assertSee('data-report-template-queue', false)
        ->assertSee('Aleppo Literacy')
        ->assertDontSee('Homs Nutrition')
        // The queue opens the template's own page, found by id, never a project.
        ->assertSee(route('report-templates.show', $covered), false);
});

test('the MEAL Manager slot holder sees every project', function () {
    $manager = mealManager();
    $first = rtqTemplate('Aleppo Literacy');
    rtqTemplate('Homs Nutrition');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forPlace($first->place())->create(['employee_id' => insertHrEmployee(firstNameEn: 'Nour')]));

    $this->actingAs($manager)
        ->get(route('report-templates.index'))
        ->assertOk()
        ->assertSee('Aleppo Literacy')
        ->assertSee('Homs Nutrition');
});

test('a pending template of a stopped center is listed but not counted as waiting to be confirmed', function () {
    rtqTemplate('Aleppo Literacy');
    $stopped = rtqTemplate('Homs Nutrition');
    rtqRow($stopped)->centers()->update(['stopped_on' => now()->subMonth()->toDateString(), 'stopped_reason' => 'Closed by HR']);

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.index')
        ->assertSee('Aleppo Literacy')
        ->assertSee('Homs Nutrition');

    expect($page->instance()->focusCounts['pending'])->toBe(1);
});

test('every visible template is listed, and a confirmed one with pending lines shows its count and the lines-added button', function () {
    $manager = mealManager();
    rtqTemplate('Settled Project', confirmed: true, lineStatuses: [ReportTemplateLineStatus::Confirmed, ReportTemplateLineStatus::Retired]);
    $grown = rtqTemplate('Growing Project', confirmed: true, lineStatuses: [ReportTemplateLineStatus::Confirmed, ReportTemplateLineStatus::Pending, ReportTemplateLineStatus::Pending], proposalName: 'Spring Hygiene');

    $page = Livewire::actingAs($manager)
        ->test('pages::report-templates.index')
        ->assertSee('Settled Project')
        ->assertSee('Growing Project')
        ->assertSeeHtml('data-to-confirm="2"')
        ->assertSee('Indicators added');
    expect($grown->fresh()->status->value)->toBe('confirmed')
        ->and($page->instance()->focusCounts['lines'])->toBe(1);
});

test('an empty list says so', function () {
    Livewire::actingAs(mealManager())
        ->test('pages::report-templates.index')
        ->assertSee('No report templates yet');
});

test('the city filter keeps the projects of that governorate', function () {
    $manager = mealManager();
    $aleppo = insertHrCity('Aleppo', 'حلب');
    rtqTemplate('Aleppo Literacy', rowAttributes: ['city_id' => $aleppo]);
    rtqTemplate('Homs Nutrition', rowAttributes: ['city_id' => insertHrCity('Homs', 'حمص')]);

    $rows = rtqRowsText(Livewire::actingAs($manager)->withQueryParams(['city' => (string) $aleppo])->test('pages::report-templates.index'));

    expect($rows)->toContain('Aleppo Literacy')->not->toContain('Homs Nutrition');
});

test('the queue runs a fixed number of queries however many templates it lists', function () {
    $manager = mealManager();

    $countQueries = function () use ($manager): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($manager)->test('pages::report-templates.index');

        return $queries;
    };

    rtqTemplate('Project One');
    $countQueries();
    $small = $countQueries();

    rtqTemplate('Project Two', proposalName: 'Second proposal');
    rtqTemplate('Project Three', confirmed: true, lineStatuses: [ReportTemplateLineStatus::Confirmed, ReportTemplateLineStatus::Pending], proposalName: 'Third proposal');
    $countQueries();
    $large = $countQueries();

    expect($large)->toBe($small);
});

test('the queue renders in Arabic', function () {
    $manager = mealManager();
    $manager->forceFill(['locale' => 'ar'])->save();
    rtqTemplate('Aleppo Literacy');

    $this->actingAs($manager)
        ->get(route('report-templates.index'))
        ->assertOk()
        ->assertSee('قوالب التقارير')
        ->assertSee('أُضيفت مؤشرات');
});

test('the sidebar links to the list for report-templates.view holders', function () {
    $link = 'href="'.route('report-templates.index').'"';

    $this->actingAs(userWithRole('MEAL'))->get(route('dashboard'))->assertOk()->assertSee($link, false);
    $this->actingAs(userWithRole('General Manager'))->get(route('dashboard'))->assertOk()->assertSee($link, false);
    $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->assertDontSee($link, false);
});

test('the tabs count what a click shows, and pressing the open tab again goes back to All', function () {
    $manager = mealManager();
    rtqTemplate('Fresh Project');
    rtqTemplate('Growing Project', confirmed: true, lineStatuses: [ReportTemplateLineStatus::Confirmed, ReportTemplateLineStatus::Pending]);
    rtqTemplate('Growing Again', confirmed: true, lineStatuses: [ReportTemplateLineStatus::Pending]);

    $page = Livewire::actingAs($manager)->test('pages::report-templates.index');

    expect($page->instance()->focusCounts)->toBe(['pending' => 1, 'lines' => 2, 'placement' => 0, 'changes' => 0, 'total' => 3]);

    $page->call('setFocus', 'lines')
        ->assertSeeText('Showing 2 of 2')
        ->assertSeeHtml('data-test="queue-tab-lines"')
        ->assertSet('focus', 'lines');

    expect(rtqRowsText($page))->toContain('Growing Project')->toContain('Growing Again')->not->toContain('Fresh Project');

    $page->call('setFocus', 'lines')
        ->assertSet('focus', '')
        ->assertSeeText('Showing 3 of 3');

    expect(rtqRowsText($page))->toContain('Fresh Project');

    $page->call('setFocus', 'bogus')
        ->assertSet('focus', '');
});

test('search narrows the counts and the list, and Reset filters is the way out of no results', function () {
    $manager = mealManager();
    rtqTemplate('Aleppo Literacy', proposalName: 'Winter WASH');
    rtqTemplate('Homs Nutrition', confirmed: true, proposalName: 'Spring Hygiene');

    $page = Livewire::actingAs($manager)->test('pages::report-templates.index')
        ->set('search', 'homs');

    expect(rtqRowsText($page))->toContain('Homs Nutrition')->not->toContain('Aleppo Literacy')
        ->and($page->instance()->focusCounts['total'])->toBe(1);

    $page->set('search', 'zzz')
        ->assertSeeHtml('data-test="reset-filters"')
        ->call('clearFilters')
        ->assertSet('search', '');

    expect(rtqRowsText($page))->toContain('Aleppo Literacy')->toContain('Homs Nutrition');
});

test('the status buttons, search and review links sit inside the component root', function () {
    $template = rtqTemplate('Aleppo Literacy');

    $html = Livewire::actingAs(mealManager())->test('pages::report-templates.index')->html();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    $xpath = new DOMXPath($dom);

    foreach (['queue-tab-pending', 'queue-tab-lines', 'queue-search'] as $hook) {
        expect($xpath->query('//*[@*[name()="wire:id"]]//*[@data-test="'.$hook.'"]')->length)->toBeGreaterThan(0, $hook);
    }

    expect($xpath->query('//*[@*[name()="wire:id"]]//a[@data-queue-open][@href="'.route('report-templates.show', $template).'"]')->length)->toBe(1);
});

test('two templates at one place are listed with their own proposals at a fixed query count', function () {
    holdMealManagerSlot();
    $manager = mealManager();
    $countQueries = function () use ($manager): int {
        $this->actingAs($manager);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('report-templates.index'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $program = Program::factory()->create();
    $cityId = insertHrCity('Queue '.Str::random(4), 'طابور');
    $centerId = insertHrCenter($cityId, 'Queue center '.Str::random(4));
    $place = new ReportPlace($cityId, $program->id, $centerId, false);
    $make = function (string $name) use ($place): ReportTemplate {
        $proposal = Proposal::factory()->create(['name' => $name]);
        $template = ReportTemplate::factory()->forPlace($place, $proposal)->create();
        $target = PlanIndicator::factory()->forProposal($proposal)->create();
        ReportTemplateLine::factory()->create(['report_template_id' => $template->id, 'plan_indicator_id' => $target->id]);

        return $template;
    };

    $make('First proposal');
    $countQueries();
    $before = $countQueries();
    $make('Second proposal');
    $make('Third proposal');

    $this->get(route('report-templates.index'))->assertSee('First proposal')->assertSee('Second proposal')->assertSee('Third proposal');
    expect($countQueries())->toBe($before);
});

test('a covered officer sees no placement choice and cannot decide one, only the MEAL Manager does', function () {
    $fixture = placementFixture();
    $officer = userWithRole('MEAL', insertHrEmployee());
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillForProposal($fixture['proposals'][0]);
    $prefiller->prefillForProposal($fixture['proposals'][1]);
    $placement = ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->sole();
    $place = $placement->place();
    DB::table('meal_coverages')->insert([
        'scope_type' => 'place',
        'scope_key' => 'place:'.$place->key(),
        'city_id' => $place->cityId,
        'program_id' => $place->programId,
        'center_id' => $place->centerId,
        'city_wide' => $place->cityWide,
        'employee_id' => $officer->employee_id,
    ]);

    Livewire::actingAs($officer)->test('pages::report-templates.index')
        ->assertDontSeeHtml('data-placement-row="'.$placement->id.'"')
        ->assertDontSeeHtml('data-new-template');
    $this->actingAs($officer)->get(route('report-templates.create', ['proposal' => $placement->proposal_id, 'place' => $place->key()]))->assertForbidden();

    Livewire::actingAs($manager = mealManager())->test('pages::report-templates.index')
        ->assertSeeHtml('data-test="placement-notice"')
        ->assertDontSeeHtml('data-placement-row="'.$placement->id.'"')
        ->assertSeeHtml('data-new-template')
        ->call('setFocus', 'placement')
        ->assertSeeHtml('data-placement-row="'.$placement->id.'"');
});

test('a reporting choice whose proposal no longer reports at that place leaves the MEAL Manager queue', function (string $change) {
    $fixture = placementFixture();
    $prefiller = app(ReportTemplatePrefiller::class);
    $prefiller->prefillForProposal($fixture['proposals'][0]);
    $prefiller->prefillForProposal($fixture['proposals'][1]);
    $placement = ReportTemplatePlacement::query()->where('proposal_id', $fixture['proposals'][1]->id)->sole();
    $manager = mealManager();

    expect(Livewire::actingAs($manager)->test('pages::report-templates.index')->instance()->focusCounts['placement'])->toBe(1);

    Activity::withoutRecording(function () use ($fixture, $change): void {
        if ($change === 'row moved to another center') {
            $fixture['rows'][1]->centers()->delete();
            $fixture['rows'][1]->centers()->create(['center_id' => insertHrCenter($fixture['cityId'], 'Other center', 'مركز آخر')]);

            return;
        }

        $fixture['proposals'][1]->forceFill(['status' => ProposalStatus::OnHold])->saveQuietly();
    });

    $page = Livewire::actingAs($manager)->test('pages::report-templates.index');

    expect($page->instance()->focusCounts['placement'])->toBe(0);
    $page->call('setFocus', 'placement')->assertDontSeeHtml('data-placement-row="'.$placement->id.'"');
})->with(['row moved to another center', 'proposal on hold']);

test('templates without a center explain that it must be set first', function (string $locale) {
    $manager = mealManager();
    $template = rtqTemplate('Center still missing');
    $template->forceFill(['center_id' => null, 'city_wide' => false])->save();
    app()->setLocale($locale);

    Livewire::actingAs($manager)->test('pages::report-templates.index')
        ->assertSeeHtml('data-center-unset')
        ->assertSee(__('report_templates.placement_center_missing'));
})->with(['en', 'ar']);

test('the cards come 12 at a time, Load more adds the next ones and a new search starts again', function () {
    $manager = mealManager();

    foreach (range(1, 14) as $number) {
        rtqTemplate('Project '.$number);
    }

    $page = Livewire::actingAs($manager)->test('pages::report-templates.index')
        ->assertSeeText('Showing 12 of 14')
        ->assertSeeHtml('data-test="load-more"')
        ->assertSeeText('Load 2 more');

    expect(substr_count($page->html(), 'data-template-card='))->toBe(12);

    $page->call('loadMore')
        ->assertSeeText('Showing 14 of 14')
        ->assertDontSeeHtml('data-test="load-more"');

    expect(substr_count($page->html(), 'data-template-card='))->toBe(14);

    $page->set('search', 'Project')->assertSet('shown', 12);
});

test('someone who only reads sees no tabs', function () {
    rtqTemplate('Read Project');
    $officer = userWithRole('MEAL', insertHrEmployee());

    Livewire::actingAs($officer)->test('pages::report-templates.index')
        ->assertDontSeeHtml('data-test="queue-focus-tabs"');
});
