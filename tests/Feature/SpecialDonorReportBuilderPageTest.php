<?php

use App\Enums\MonthlyReportStatus;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorReport;
use App\Models\MonthlyReportAnswer;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| The special donor report builder page (2026-12-09): program first, its
| Active proposals of one donor, months locked to the grants, parts that say
| what exists, then save and track.
*/

beforeEach(function () {
    $this->travelTo('2026-12-09 10:00:00');
    $this->moneyHolder = userWithRole('Public Relations Manager');
    $this->meal = Activity::withoutRecording(fn (): User => User::factory()->create());
    $this->meal->givePermissionTo(['reports.aggregate', 'proposals.view', 'reports.view']);
    $this->program = Program::factory()->create(['name_en' => 'Protection']);
    $this->empty = Program::factory()->create(['name_en' => 'Nutrition']);
    $this->donor = Activity::withoutRecording(fn (): Donor => Donor::factory()->create(['is_internal' => false]));
    $this->a = specialReportProposal($this->program, $this->donor, ['name' => 'Child protection', 'actual_date_begin' => '2026-03-01', 'actual_date_end' => '2027-02-28']);
    // A figure inside this grant's months, so the report has an indicator to show.
    donorReportFigures($this->a['center'], '2026-04', $this->a['library'], [$this->a['target']->id => ['value' => 5]]);
});

function builder(User $user, array $query = [])
{
    return Livewire::withQueryParams($query)->actingAs($user)->test('pages::donor-reports.compose');
}

test('the builder needs reports.aggregate', function () {
    $this->actingAs(userWithRole('Financial'))->get(route('donor-reports.compose'))->assertForbidden();
    $this->actingAs($this->meal)->get(route('donor-reports.compose'))->assertOk()->assertSee('data-test="special-empty-step"', false);
});

test('a program without Active proposals cannot be chosen', function () {
    builder($this->meal)
        ->assertSeeHtml('data-test="program-card-'.$this->program->id.'"')
        ->assertSeeHtmlInOrder(['disabled', 'data-test="program-card-'.$this->empty->id.'"']);
});

test('choosing a program lists only its Active proposals, blocked rows say why', function () {
    $approved = specialReportProposal($this->program, $this->donor, ['name' => 'Approved only', 'status' => ProposalStatus::Approved])['proposal'];
    $noAgreement = specialReportProposal($this->program, $this->donor, ['name' => 'Missing agreement'], withAgreement: false)['proposal'];

    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->assertSeeHtml('data-test="proposal-row-'.$this->a['proposal']->id.'"')
        ->assertDontSeeHtml('data-test="proposal-row-'.$approved->id.'"')
        ->assertSeeHtml('data-test="proposal-row-'.$noAgreement->id.'"')
        ->assertSeeText(__('donor_reports.special.blocked.no_agreement'));
});

test('after one tick, another donor is greyed out', function () {
    $other = specialReportProposal($this->program, null, ['name' => 'Other donor'])['proposal'];

    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeText(__('donor_reports.special.blocked.other_donor'))
        ->call('toggleProposal', $other->id)
        ->assertNotFound();
});

test('ticking a proposal opens its whole grant so far, outside and unfinished months locked', function () {
    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSet('fromMonth', '2026-03')
        ->assertSet('toMonth', '2026-11')
        ->assertSeeHtml('data-test="month-2026-02" data-month-state="outside"')
        ->assertSeeHtml('data-test="month-2026-12" data-month-state="future"')
        ->assertSeeHtml('data-special-block="'.$this->a['proposal']->id.'"')
        ->call('pickMonth', '2026-02')
        ->assertNotFound();
});

test('quick ranges and month clicks set the range', function () {
    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->call('quickRange', '3')
        ->assertSet('fromMonth', '2026-09')
        ->assertSet('toMonth', '2026-11')
        ->call('pickMonth', '2026-05')
        ->call('pickMonth', '2026-04')
        ->assertSet('fromMonth', '2026-04')
        ->assertSet('toMonth', '2026-05');
});

test('a part with nothing in the months is locked and says so', function () {
    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeText(__('donor_reports.special.none.files'))
        ->assertSeeHtmlInOrder(['disabled', 'data-test="part-files"']);
});

test('the finance switch is only for money holders', function () {
    builder($this->meal)->call('chooseProgram', $this->program->id)->call('toggleProposal', $this->a['proposal']->id)
        ->assertDontSeeHtml('data-test="part-finance"');
    builder($this->moneyHolder)->call('chooseProgram', $this->program->id)->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeHtml('data-test="part-finance"');
});

test('typing the report name does not compose the report again', function () {
    $page = builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page->set('title', 'Board update');
    $composed = collect(DB::getQueryLog())->contains(fn (array $query): bool => str_contains($query['query'], 'monthly_reports'));
    DB::disableQueryLog();

    expect($composed)->toBeFalse();
});

test('a ticked proposal that stops being Active is dropped and named', function () {
    $page = builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id);

    $this->a['proposal']->forceFill(['status' => ProposalStatus::Completed])->saveQuietly();

    $page->call('quickRange', 'all')
        ->assertSet('proposalIds', [])
        ->assertSeeText(__('donor_reports.special.proposal_not_eligible', ['name' => 'Child protection']));
});

test('the steps appear one by one, Save only with the last ones', function () {
    builder($this->meal)
        ->assertSeeHtml('data-builder-step="program"')
        ->assertDontSeeHtml('data-builder-step="proposals"')
        ->assertDontSeeHtml('data-save-bar')
        ->call('chooseProgram', $this->program->id)
        ->assertSeeHtml('data-builder-step="proposals"')
        ->assertDontSeeHtml('data-builder-step="months"')
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeHtml('data-builder-step="months"')
        ->assertSeeHtml('data-builder-step="parts"')
        ->assertSeeHtml('data-builder-step="save"')
        ->assertSeeHtml('data-save-bar');
});

test('Save stays grey, not a faded red, until everything is set', function () {
    $html = builder($this->meal)->call('chooseProgram', $this->program->id)->call('toggleProposal', $this->a['proposal']->id)->html();

    expect($html)->toMatch('/<button type="button" disabled class="[^"]*bg-secondary-soft[^"]*" data-test="save-special-report">/');
});

test('hiding every center of a proposal holds Save and says why', function () {
    $second = donorReportCenter($this->a['proposal'], program: $this->program);

    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->set('dueOn', '2026-12-31')
        ->set('responsibleEmployeeId', (string) insertHrEmployee())
        ->call('toggleCenter', $this->a['proposal']->id, $this->a['center']->id)
        ->call('toggleCenter', $this->a['proposal']->id, $second->id)
        ->assertSeeText(__('donor_reports.special.need.centers'));
});

test('hiding every indicator turns the Indicators part off', function () {
    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeText(trans_choice('donor_reports.special.has.indicators', 1, ['count' => 1]))
        ->call('toggleIndicator', $this->a['proposal']->id, $this->a['target']->indicator_id)
        ->assertSeeText(__('donor_reports.special.none.indicators'));
});

test('a long proposal list says how many are not shown', function () {
    Activity::withoutRecording(function () {
        foreach (range(1, 52) as $n) {
            $proposal = Proposal::factory()->create(['donor_id' => $this->donor->id, 'status' => ProposalStatus::Active, 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31', 'name' => 'Bulk '.$n]);
            ProposalLocation::factory()->create(['proposal_id' => $proposal->id, 'program_id' => $this->program->id]);
        }
    });

    builder($this->meal)->call('chooseProgram', $this->program->id)
        ->assertSeeHtml('data-more-proposals')
        ->assertSeeText(trans_choice('donor_reports.special.more_rows', 3, ['count' => 3]));
});

test('a proposal without grant dates links an editor to set them', function () {
    $undated = specialReportProposal($this->program, $this->donor, ['name' => 'Undated'])['proposal'];
    $undated->forceFill(['actual_date_end' => null, 'extended_date_end' => null])->saveQuietly();

    builder($this->meal)->call('chooseProgram', $this->program->id)
        ->assertSeeText(__('donor_reports.grant_dates_who'))
        ->assertDontSeeHtml('data-set-grant-dates');

    $this->meal->givePermissionTo('proposals.update');

    builder($this->meal->fresh())->call('chooseProgram', $this->program->id)
        ->assertSeeHtml('data-set-grant-dates');
});

test('values set by hand in the browser are cleaned, never break the page', function () {
    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->set('proposalIds', ['x', (string) $this->a['proposal']->id])
        ->set('hiddenIndicators', ['y' => 'z'])
        ->set('dueOn', 'not-a-date')
        ->call('quickRange', 'all')
        ->assertSet('proposalIds', [$this->a['proposal']->id])
        ->assertSet('hiddenIndicators', [])
        ->assertSet('dueOn', '');
});

test('an Active grant that already ended offers its months up to its end only', function () {
    $ended = specialReportProposal($this->program, $this->donor, ['name' => 'Ended grant', 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-06-30'])['proposal'];

    builder($this->meal)->call('chooseProgram', $this->program->id)->call('toggleProposal', $ended->id)
        ->assertSet('fromMonth', '2026-01')
        ->assertSet('toMonth', '2026-06')
        ->assertSeeHtml('data-test="month-2026-07" data-month-state="outside"');
});

test('each proposal block has its own ids', function () {
    builder($this->meal)->call('chooseProgram', $this->program->id)->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeHtml('id="snapshot-'.$this->a['proposal']->id.'-indicators"')
        ->assertDontSeeHtml('id="snapshot-indicators"');
});

test('the live report shows only the report: no warnings, no facts box, no red rule lines', function () {
    donorReportMonth($this->a['center'], '2026-06', MonthlyReportStatus::Submitted);

    $html = builder($this->meal)->call('chooseProgram', $this->program->id)->call('toggleProposal', $this->a['proposal']->id)->html();

    expect($html)->toContain('data-special-cover')
        ->toContain('data-snapshot-indicators')
        ->not->toContain('data-completeness-warning')
        ->not->toContain('data-no-validated-data')
        ->not->toContain('data-snapshot-header')
        ->not->toContain('border-t-primary')
        ->not->toContain('shadow-[inset_3px_0_0_var(--color-primary)]')
        ->toContain(__('donor_reports.special.kind'));
});

test('narratives read month by month, latest first, with an all-months view', function () {
    MonthlyReportAnswer::factory()->create(['monthly_report_id' => donorReportMonth($this->a['center'], '2026-04')->id, 'question_text' => 'What went well?', 'answer' => 'April went well.']);
    MonthlyReportAnswer::factory()->create(['monthly_report_id' => donorReportMonth($this->a['center'], '2026-05')->id, 'question_text' => 'What went well?', 'answer' => 'May went well.']);

    builder($this->meal)->call('chooseProgram', $this->program->id)->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeHtml('data-narrative-months')
        ->assertSeeHtml('data-narrative-month="2026-04"')
        ->assertSeeHtml('data-narrative-month="2026-05"')
        ->assertSeeHtml('data-narrative-all-view')
        ->assertSeeHtml('data-narrative-row="2026-04"')
        ->assertSeeHtml('line-clamp-2')
        ->assertSeeHtml("x-data=\"{ month: '2026-05' }\"")
        ->assertSeeText('May went well.');
});

test('switching months changes what the parts say', function () {
    builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeText(trans_choice('donor_reports.special.has.indicators', 1, ['count' => 1]))
        ->call('pickMonth', '2026-08')
        ->call('pickMonth', '2026-09')
        ->assertSeeText(__('donor_reports.special.none.indicators'));
});

test('a proposal link preselects its program and ticks it', function () {
    builder($this->meal, ['proposal' => $this->a['proposal']->id])
        ->assertSet('programId', $this->program->id)
        ->assertSet('proposalIds', [$this->a['proposal']->id])
        ->assertSet('fromMonth', '2026-03');
});

test('save is held until the due date and responsible are set, then saves and opens the report', function () {
    $responsible = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Owner');

    $page = builder($this->meal)
        ->call('chooseProgram', $this->program->id)
        ->call('toggleProposal', $this->a['proposal']->id)
        ->assertSeeText(__('donor_reports.special.need.due'))
        ->set('dueOn', '2026-12-31')
        ->set('responsibleEmployeeId', (string) $responsible)
        ->assertSeeText(__('donor_reports.special.save_ready'))
        ->call('save')
        ->assertHasNoErrors();

    $report = DonorReport::query()->sole();
    $page->assertRedirect(route('donor-reports.show', $report));
    expect($report->isSpecial())->toBeTrue()
        ->and($report->program_id)->toBe($this->program->id)
        ->and($report->snapshot['settings']['parts'])->toBe(['indicators']);
});
