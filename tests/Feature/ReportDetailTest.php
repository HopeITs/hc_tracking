<?php

use App\Enums\ReportStatus;
use App\Models\Activity;
use App\Models\AnnualPlan;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportFile;
use App\Models\User;
use App\Notifications\SubjectLinks;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('guests are redirected from report detail', function () {
    $report = Report::factory()->create();

    $this->get(route('reports.show', $report))->assertRedirect(route('login'));
});

test('report detail shows the figure its target and its author', function () {
    $user = User::factory()->role('General Manager')->create();
    $author = User::factory()->create(['name' => 'Layla Haddad']);
    $report = Report::factory()->create(['user_id' => $author->id, 'value' => '9500.00']);

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk()
        ->assertSeeText('9,500')
        ->assertSeeText('Layla Haddad')
        ->assertSeeText($report->planIndicator->indicator->name);
});

test('report detail renders the four narrative sections and the narrative window', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->withNarrative()->create([
        'key_achievements' => 'Achievements text goes here.',
        'challenges' => 'Challenges text goes here.',
        'lessons_learned' => 'Lessons text goes here.',
        'next_period_plans' => 'Plans text goes here.',
    ]);

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk()
        ->assertSeeText('Achievements text goes here.')
        ->assertSeeText('Challenges text goes here.')
        ->assertSeeText('Lessons text goes here.')
        ->assertSeeText('Plans text goes here.')
        ->assertSeeText($report->period_start->format('M j, Y'))
        ->assertSeeText($report->period_end->format('M j, Y'));
});

test('report detail renders without narrative sections when they are null', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create();

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk();
});

test('submitting for review moves a draft report to reviewed and stamps the submit date', function () {
    $report = Report::factory()->create(['status' => ReportStatus::Draft, 'submit_date' => null]);
    $user = reportAuthor($report);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->call('submitForReview')
        ->assertHasNoErrors();

    $report->refresh();

    expect($report->status)->toBe(ReportStatus::Reviewed)
        ->and($report->submit_date)->not->toBeNull();
});

test('submitting for review is a no-op when the report is not a draft', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create(['status' => ReportStatus::Reviewed, 'submit_date' => '2026-03-01']);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->call('submitForReview');

    expect($report->refresh()->status)->toBe(ReportStatus::Reviewed);
});

test('approving a reviewed report moves it to approved', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create(['status' => ReportStatus::Reviewed]);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->call('approve')
        ->assertHasNoErrors();

    expect($report->refresh()->status)->toBe(ReportStatus::Approved);
});

test('approving is a no-op when the report is not reviewed', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create(['status' => ReportStatus::Draft]);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->call('approve');

    expect($report->refresh()->status)->toBe(ReportStatus::Draft);
});

test('returning to draft is valid from reviewed or approved', function () {
    $user = User::factory()->role('General Manager')->create();

    $reviewed = Report::factory()->create(['status' => ReportStatus::Reviewed]);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $reviewed])
        ->call('returnToDraft')
        ->assertHasNoErrors();

    expect($reviewed->refresh()->status)->toBe(ReportStatus::Draft);

    $approved = Report::factory()->create(['status' => ReportStatus::Approved]);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $approved])
        ->call('returnToDraft')
        ->assertHasNoErrors();

    expect($approved->refresh()->status)->toBe(ReportStatus::Draft);
});

test('returning to draft is a no-op when the report is already a draft', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create(['status' => ReportStatus::Draft]);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->call('returnToDraft');

    expect($report->refresh()->status)->toBe(ReportStatus::Draft);
});

test('marking a report seen by meal is a one way acknowledgement', function () {
    $user = User::factory()->role('MEAL')->create();
    $report = Report::factory()->create(['is_seen_by_meal' => false]);

    $component = Livewire::actingAs($user)->test('pages::reports.show', ['report' => $report]);

    $component->call('markSeenByMeal');

    expect($report->refresh()->is_seen_by_meal)->toBeTrue()
        ->and(method_exists($component->instance(), 'markUnseenByMeal'))->toBeFalse();
});

test('report detail renders a report with no files', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create();

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk()
        ->assertSeeText('No files recorded');
});

test('file records cannot be added, edited or deleted on a locked report', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->approved()->create();
    $file = ReportFile::factory()->create(['report_id' => $report->id, 'path' => 'untouched.pdf']);

    $component = Livewire::actingAs($user)->test('pages::reports.show', ['report' => $report]);

    $component->call('openCreateFileModal')->assertSet('showFileModal', false);
    $component->call('openEditFileModal', $file->id)->assertSet('showFileModal', false);
    $component->call('confirmDeleteFile', $file->id)->assertSet('showDeleteFileModal', false);

    $this->assertDatabaseHas('report_files', ['id' => $file->id, 'path' => 'untouched.pdf']);
});

test('the add file action is hidden once a report is locked', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->approved()->create();

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk()
        ->assertDontSee('wire:click="openCreateFileModal"', false);
});

test('returning a report to draft clears its submit date', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->reviewed()->create(['submit_date' => '2026-04-02']);

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->call('returnToDraft');

    $row = DB::table('reports')->find($report->id);

    expect($row->status)->toBe(ReportStatus::Draft->value)
        ->and($row->submit_date)->toBeNull();
});

test('a draft can be edited from its own page, and deleting it returns to the directory', function () {
    $report = Report::factory()
        ->for(PlanIndicator::factory()->forAnnualPlan(AnnualPlan::factory()->create(['year' => 2026])))
        ->create(['value' => 100, 'planned_date' => '2026-06-30']);
    $user = reportAuthor($report);

    $component = Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->assertSeeHtml('data-test="edit-report-button"')
        ->call('openEditModal', $report->id)
        ->set('value', '150')
        ->call('saveReport')
        ->assertHasNoErrors()
        ->assertSee('150');

    expect((float) DB::table('reports')->find($report->id)->value)->toBe(150.0);

    $component->call('confirmDeleteReport', $report->id)
        ->call('deleteReport')
        ->assertRedirect(route('active-reports.index'));

    expect(DB::table('reports')->find($report->id))->toBeNull();
});

test('a locked report offers neither edit nor delete', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->approved()->create();

    Livewire::actingAs($user)
        ->test('pages::reports.show', ['report' => $report])
        ->assertDontSeeHtml('data-test="edit-report-button"')
        ->assertDontSeeHtml('data-test="delete-report-button"');
});

test('the detail page rates the whole target from approved reports, not this one figure', function () {
    $user = User::factory()->role('General Manager')->create();
    $target = PlanIndicator::factory()->create(['target' => 1000]);
    Report::factory()->approved()->for($target)->create(['value' => 300]);
    $draft = Report::factory()->for($target)->create(['value' => 900]);

    $component = Livewire::actingAs($user)->test('pages::reports.show', ['report' => $draft]);

    expect($component->instance()->achievement())->toBe(30);
    $component->assertSee(__('reports.counts_toward_the_target_once_approved'));
});

test('the detail page links back along the chain to the indicator and its targets', function () {
    $user = User::factory()->role('General Manager')->create();
    $report = Report::factory()->create();
    $framework = app(SubjectLinks::class)->routeFor('plan_indicator', $report->plan_indicator_id);

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk()
        ->assertSee(e($framework), false);
});

/**
 * A mirror row of a monthly report (contracts Â§13 "Mirrors in reports").
 */
function monthlyMirror(ReportStatus $status, User $author): Report
{
    return Activity::withoutRecording(fn (): Report => Report::factory()->create([
        'monthly_report_id' => MonthlyReport::factory()->create()->id,
        'user_id' => $author->id,
        'status' => $status,
    ]));
}

test('a monthly report mirror sends whoever may view the monthly report to it, with no report controls of its own', function () {
    $author = User::factory()->role('Media Team')->create();
    $draft = monthlyMirror(ReportStatus::Draft, $author);

    $this->actingAs($author)->get(route('reports.show', $draft))
        ->assertRedirect(route('monthly-reports.show', $draft->monthlyReport));

    // Someone who may not view the monthly report still gets the page, read only, linking to it.
    Livewire::actingAs(User::factory()->create())
        ->test('pages::reports.show', ['report' => $draft])
        ->assertSeeText(__('reports.monthly_report_chip'))
        ->assertDontSeeHtml('data-test="edit-report-button"')
        ->assertDontSeeHtml('data-test="delete-report-button"')
        ->assertDontSeeHtml('data-test="submit-for-review-button"')
        ->assertDontSeeHtml('data-test="create-file-button"');
});

test('the report form refuses to open, save or delete a monthly report mirror', function () {
    $author = User::factory()->create();
    $mirror = monthlyMirror(ReportStatus::Draft, $author);
    $page = fn () => Livewire::actingAs($author)->test('pages::reports.show', ['report' => $mirror]);

    $page()->call('openEditModal', $mirror->id)
        ->assertSet('showReportModal', false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === __('reports.mirror_read_only'));

    $page()->call('confirmDeleteReport', $mirror->id)
        ->assertSet('showDeleteReportModal', false);

    expect(DB::table('reports')->find($mirror->id))->not->toBeNull();
});

test('report detail names the place its target is committed at and links to it', function () {
    $user = User::factory()->role('General Manager')->create();
    $row = ProposalLocation::factory()->create(['program_id' => Program::factory()->create(['name_en' => 'Harbour Programme'])->id]);
    $report = Report::factory()->for(PlanIndicator::factory()->create(['proposal_location_id' => $row->id]))->create();

    $this->actingAs($user)
        ->get(route('reports.show', $report))
        ->assertOk()
        ->assertSeeText('Harbour Programme')
        ->assertSee(route('projects.show', $row));
});

test('a monthly report copy opens its monthly report instead; a hand-typed report still renders with Back to the Report Tracker', function () {
    $user = User::factory()->role('Super Admin')->create();
    $monthly = MonthlyReport::factory()->create();
    $copy = Report::factory()->create(['monthly_report_id' => $monthly->id]);
    $typed = Report::factory()->create();

    $this->actingAs($user)->get(route('reports.show', $copy))->assertRedirect(route('monthly-reports.show', $monthly));

    $this->actingAs($user)->get(route('reports.show', $typed))
        ->assertOk()
        ->assertSeeHtml('href="'.e(route('active-reports.index')).'"');
});
