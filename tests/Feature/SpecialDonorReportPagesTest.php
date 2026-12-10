<?php

use App\Actions\DonorReports\SaveSpecialDonorReport;
use App\Enums\ActiveReportType;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorReport;
use App\Models\Program;
use App\Models\User;
use App\Support\Reporting\ActiveReports;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| A saved special donor report (2026-12-09) on the report page, in print, in
| the CSV and in the Report Tracker: one block per proposal, only the parts
| that were switched on, money only for money holders.
*/

beforeEach(function () {
    $this->travelTo('2026-12-09 10:00:00');
    $this->moneyHolder = userWithRole('Public Relations Manager');
    $this->actingAs($this->moneyHolder);
    $this->meal = Activity::withoutRecording(fn (): User => User::factory()->create());
    $this->meal->givePermissionTo(['reports.aggregate', 'proposals.view', 'reports.view']);
    $this->program = Program::factory()->create(['name_en' => 'Protection']);
    $donor = Activity::withoutRecording(fn (): Donor => Donor::factory()->create(['is_internal' => false]));
    $this->a = specialReportProposal($this->program, $donor, ['name' => 'Child protection']);
    $this->b = specialReportProposal($this->program, $donor, ['name' => 'Safe spaces']);
    $this->report = app(SaveSpecialDonorReport::class)->handle($this->moneyHolder, [
        'programId' => $this->program->id,
        'proposalIds' => [$this->a['proposal']->id, $this->b['proposal']->id],
        'fromMonth' => '2026-01',
        'toMonth' => '2026-03',
        'settings' => ['parts' => ['indicators', 'finance']],
        'audience' => 'donor',
        'dueOn' => '2026-12-31',
        'responsibleEmployeeId' => insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Owner'),
    ]);
});

test('the report page shows one block per proposal and only the parts switched on', function () {
    Livewire::actingAs($this->meal)->test('pages::donor-reports.show', ['donorReport' => $this->report])
        ->assertSeeHtml('data-special-cover')
        ->assertSeeHtml('data-special-block="'.$this->a['proposal']->id.'"')
        ->assertSeeHtml('data-special-block="'.$this->b['proposal']->id.'"')
        ->assertSeeHtml('data-snapshot-indicators')
        ->assertDontSeeHtml('data-snapshot-narratives')
        ->assertDontSeeHtml('data-snapshot-finance')
        ->assertSeeInOrder(['data-report-owner', 'Child protection', 'Safe spaces'], false);
});

test('the saved custom report reads as a report: named custom, no warnings, no agreement link', function () {
    Livewire::actingAs($this->moneyHolder)->test('pages::donor-reports.show', ['donorReport' => $this->report])
        ->assertSeeText(__('donor_reports.special.kind'))
        ->assertDontSeeHtml('data-completeness-warning')
        ->assertDontSeeHtml('data-snapshot-header')
        ->assertDontSeeHtml('data-agreement-link')
        ->assertDontSeeHtml('border-t-primary');
});

test('a money holder sees each block finance', function () {
    Livewire::actingAs($this->moneyHolder)->test('pages::donor-reports.show', ['donorReport' => $this->report])
        ->assertSeeHtml('data-snapshot-finance');
});

test('print shows both blocks', function () {
    $this->actingAs($this->meal)->get(route('donor-reports.print', $this->report))
        ->assertOk()
        ->assertSee('data-special-block="'.$this->a['proposal']->id.'"', false)
        ->assertSee('data-special-block="'.$this->b['proposal']->id.'"', false);
});

test('the CSV has a proposal column with rows for both proposals and no money for MEAL', function () {
    $csv = $this->actingAs($this->meal)->get(route('donor-reports.export', $this->report))->assertOk()->streamedContent();

    expect($csv)->toContain(__('donor_reports.special.proposal_column'))
        ->and($csv)->toContain('Child protection')
        ->and($csv)->toContain('Safe spaces')
        ->and($csv)->not->toContain(__('donor_reports.received'));
});

test('a special report frozen before 2026-12-10 names its centers under project_id and still reads', function () {
    $frozen = json_decode(str_replace('"location_id":', '"project_id":', (string) json_encode($this->report->snapshot)), true);
    DB::table('donor_reports')->where('id', $this->report->id)->update(['snapshot' => json_encode($frozen)]);

    $centerName = (string) collect($frozen['proposals'][0]['centers'])->sole()['name'];

    expect(json_encode($frozen))->not->toContain('location_id')
        ->and($frozen['proposals'][0]['indicators'][0]['centers'][0]['project_id'])->toBe($this->a['center']->id);

    Livewire::actingAs($this->meal)->test('pages::donor-reports.show', ['donorReport' => $this->report->fresh()])
        ->assertSeeHtml('data-special-block="'.$this->a['proposal']->id.'"');

    expect($this->actingAs($this->meal)->get(route('donor-reports.export', $this->report))->assertOk()->streamedContent())
        ->toContain($centerName);
});

test('regular reports no longer offer the builder, on the report page or the agreement page', function () {
    $responsibleId = insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Writer');
    $responsible = userWithRole('Public Relations Manager', $responsibleId);
    $agreement = $this->a['proposal']->donorProposals->first();
    $regular = Activity::withoutRecording(fn () => DonorReport::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'responsible_employee_id' => $responsibleId,
        'type' => 'narrative',
        'submitted_on' => null,
    ]));

    Livewire::actingAs($responsible)->test('pages::donor-reports.show', ['donorReport' => $regular])
        ->assertDontSeeHtml('data-test="compose-assigned-donor-report"');
    Livewire::actingAs($responsible)->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->assertDontSeeHtml('data-test="compose-donor-report"');
});

test('the Tracker files a special report under its program', function () {
    $regular = Activity::withoutRecording(fn () => DonorReport::factory()->composed()->create());
    ActiveReports::forget();

    $rows = app(ActiveReports::class)->for($this->moneyHolder)->where('type', ActiveReportType::Donor)->keyBy('id');

    expect($rows[$this->report->id]->programId)->toBe($this->program->id)
        ->and($rows[$this->report->id]->context)->toBe(trans_choice('donor_reports.special.proposals_count', 2, ['count' => 2, 'name' => 'Child protection']))
        ->and($rows[$regular->id]->programId)->toBeNull()
        ->and($rows[$this->report->id]->search)->toContain('safe spaces');
});

test('a saved special report gives each block its own ids', function () {
    Livewire::actingAs($this->meal)->test('pages::donor-reports.show', ['donorReport' => $this->report])
        ->assertSeeHtml('id="snapshot-'.$this->a['proposal']->id.'-indicators"')
        ->assertSeeHtml('id="snapshot-'.$this->b['proposal']->id.'-indicators"')
        ->assertDontSeeHtml('data-tour="donor-report-indicators"');
});
