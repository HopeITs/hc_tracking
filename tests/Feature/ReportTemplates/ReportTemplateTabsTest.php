<?php

use App\Models\Activity;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The template page's Preview, Calendar and History tabs (Task 1.7): read
| only, so typing or switching a tab never writes. Quarter-end questions are
| shown only for the proposals whose own quarter ends in the month (Q14).
*/

beforeEach(fn () => $this->travelTo('2026-12-02 10:00:00'));

/**
 * A template shared by a January-start and a November-start proposal.
 *
 * @return array{template: ReportTemplate, january: Proposal, november: Proposal}
 */
function rttTemplate(): array
{
    return Activity::withoutRecording(function (): array {
        $template = ReportTemplate::factory()->create();
        $template->proposals()->detach();
        $january = Proposal::factory()->create(['name' => 'January grant', 'planned_date_begin' => '2026-01-10', 'planned_date_end' => '2027-12-31']);
        $november = Proposal::factory()->create(['name' => 'November grant', 'planned_date_begin' => '2026-11-03', 'planned_date_end' => '2027-12-31']);
        $template->proposals()->attach([$january->id => ['joined_at' => now()], $november->id => ['joined_at' => now()]]);

        return ['template' => $template, 'january' => $january, 'november' => $november];
    });
}

/**
 * @param  array<string, mixed>  $attributes
 */
function rttLine(ReportTemplate $template, Proposal $proposal, string $status, array $attributes = []): ReportTemplateLine
{
    return Activity::withoutRecording(function () use ($template, $proposal, $status, $attributes): ReportTemplateLine {
        $library = LibraryIndicator::factory()->create(['name_en' => 'Line '.fake()->unique()->word()]);
        $indicator = Indicator::factory()->create(['library_indicator_id' => $library->id]);
        $target = PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id]);

        return ReportTemplateLine::factory()->create([
            'report_template_id' => $template->id,
            'plan_indicator_id' => $target->id,
            'status' => $status,
            'schedule' => 'monthly',
            'effective_from' => '2026-10-01',
            'effective_to' => null,
            ...$attributes,
        ]);
    });
}

function rttQuestion(ReportTemplate $template, string $frequency, string $text): ReportTemplateQuestion
{
    return Activity::withoutRecording(fn () => ReportTemplateQuestion::factory()->create([
        'report_template_id' => $template->id, 'frequency' => $frequency, 'text_en' => $text, 'text_ar' => $text, 'is_active' => true,
    ]));
}

/**
 * @param  array<string, string>  $with
 */
function rttPage(ReportTemplate $template, string $tab, array $with = []): Testable
{
    return Livewire::actingAs(mealManager())
        ->withQueryParams(['tab' => $tab, ...$with])
        ->test('pages::report-templates.show', ['reportTemplate' => $template]);
}

function rttName(ReportTemplateLine $line): string
{
    return $line->planIndicator->indicator->libraryIndicator->localizedName();
}

test('the page opens on Build and the tab bar names the four tabs', function () {
    $made = rttTemplate();

    Livewire::actingAs(mealManager())->test('pages::report-templates.show', ['reportTemplate' => $made['template']])
        ->assertSet('templateTab', 'build')
        ->assertSeeHtml('id="lines"')
        ->assertSee('Preview a month')
        ->assertSee('Calendar')
        ->assertSee('History');
});

test('an unknown tab falls back to Build', function () {
    $made = rttTemplate();

    rttPage($made['template'], 'bogus')->assertSeeHtml('id="lines"');
});

test('the preview of December asks only the January grant its quarter-end questions', function () {
    $made = rttTemplate();
    rttQuestion($made['template'], 'monthly', 'How did the month go?');
    rttQuestion($made['template'], 'quarter_end', 'What changed this quarter?');

    rttPage($made['template'], 'preview', ['month' => '2026-12'])
        ->assertSee('How did the month go?')
        ->assertSee('Quarter-end questions')
        ->assertSee('January grant')
        ->assertDontSee('November grant')
        ->assertSee('Quarter 4 of this proposal, counted from its start in Jan 2026');

    rttPage($made['template'], 'preview', ['month' => '2027-01'])
        ->assertSee('November grant')
        ->assertDontSee('January grant')
        ->assertSee('Quarter 1 of this proposal, counted from its start in Nov 2026');
});

test('the preview lists confirmed lines due and notes the pending ones', function () {
    $made = rttTemplate();
    $confirmed = rttLine($made['template'], $made['january'], 'confirmed');
    $pending = rttLine($made['template'], $made['january'], 'pending');

    rttPage($made['template'], 'preview', ['month' => '2026-12'])
        ->assertSee(rttName($confirmed))
        ->assertSee('Not asked yet: the MEAL Manager has not confirmed them')
        ->assertSee(rttName($pending));
});

test('the preview of the retire month lists the retired line, and the month after does not', function () {
    $made = rttTemplate();
    $retired = rttLine($made['template'], $made['january'], 'retired', ['effective_to' => '2026-12-01']);

    rttPage($made['template'], 'preview', ['month' => '2026-12'])->assertSee(rttName($retired));
    rttPage($made['template'], 'preview', ['month' => '2027-01'])->assertDontSee(rttName($retired));
});

test('the preview writes nothing', function () {
    $made = rttTemplate();
    rttQuestion($made['template'], 'monthly', 'Monthly one');
    $before = [Activity::query()->count(), ReportTemplateQuestion::query()->count()];

    rttPage($made['template'], 'preview', ['month' => '2026-12']);

    expect([Activity::query()->count(), ReportTemplateQuestion::query()->count()])->toBe($before);
});

test('the calendar marks a confirmed line solid, a pending one ringed and a retired one grey', function () {
    $made = rttTemplate();
    $confirmed = rttLine($made['template'], $made['january'], 'confirmed');
    $pending = rttLine($made['template'], $made['january'], 'pending');
    $retired = rttLine($made['template'], $made['january'], 'retired', ['effective_to' => '2026-11-01']);
    rttQuestion($made['template'], 'monthly', 'Monthly one');
    rttQuestion($made['template'], 'quarter_end', 'Quarter one');

    rttPage($made['template'], 'calendar', ['year' => '2026'])
        ->assertSeeHtml('data-cal-line="'.$confirmed->id.'"')
        ->assertSeeHtml('data-cal-line="'.$pending->id.'"')
        ->assertSeeHtml('data-cal-line="'.$retired->id.'"')
        ->assertSeeHtml('data-cal-mark="due"')
        ->assertSeeHtml('data-cal-mark="pending"')
        ->assertSeeHtml('data-cal-mark="retired"')
        ->assertSeeHtml('data-cal-mark="question"')
        ->assertSeeHtml('data-cal-mark="quarter"')
        ->assertSeeHtml('data-cal-current')
        ->assertSee('How to read the calendar')
        ->assertSee('Indicator asked in that month’s report.')
        ->assertSee('Retired indicator: it was asked in these past months and stopped after.')
        ->assertSee('This month.');
});

test('without quarter-end questions or fields neither tab shows quarter rows', function () {
    $made = rttTemplate();
    rttQuestion($made['template'], 'monthly', 'Monthly one');

    rttPage($made['template'], 'calendar', ['year' => '2026'])
        ->assertDontSeeHtml('data-cal-quarter=')
        ->assertDontSeeHtml('data-cal-mark="quarter"');

    $preview = rttPage($made['template'], 'preview', ['month' => '2026-12'])
        ->assertDontSee('Quarter-end questions');

    expect($preview->instance()->monthPreview['quarters'])->toBe([]);
});

test('a quarter-end mark differs from an indicator that is due', function () {
    $made = rttTemplate();
    rttLine($made['template'], $made['january'], 'confirmed');
    rttQuestion($made['template'], 'quarter_end', 'Quarter one');

    $html = rttPage($made['template'], 'calendar', ['year' => '2026'])->html();
    preg_match('/class="([^"]*)" data-cal-mark="due"/', $html, $due);
    preg_match('/class="([^"]*)" data-cal-mark="quarter"/', $html, $quarter);

    expect($due[1] ?? null)->not->toBeNull()
        ->and($quarter[1] ?? null)->not->toBeNull()
        ->and($quarter[1])->not->toBe($due[1]);
});

test('the calendar offers the years of the template window', function () {
    $made = rttTemplate();

    rttPage($made['template'], 'calendar')
        ->assertSee('2026')
        ->assertSee('2027')
        ->call('setCalendarYear', '2027')
        ->assertSet('calendarYear', '2027');
});

test('the history lists the template activity newest first', function () {
    $made = rttTemplate();
    $actor = User::factory()->create();
    $row = ['actor_id' => $actor->id, 'subject_type' => 'report_template', 'subject_id' => $made['template']->id, 'module' => 'report-templates', 'changes' => [], 'properties' => []];
    $old = Activity::query()->create([...$row, 'event' => 'report_template.created']);
    $new = Activity::query()->create([...$row, 'event' => 'report_template.confirmed']);

    $html = rttPage($made['template'], 'history')->assertSeeHtml('data-activity-timeline')->html();

    expect(strpos($html, 'activity-'.$new->id))->toBeLessThan(strpos($html, 'activity-'.$old->id));
});
