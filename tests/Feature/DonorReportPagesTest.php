<?php

use App\Actions\DonorReports\SaveDonorReportSnapshot;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\LibraryIndicator;
use App\Models\TransfersTracking;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/*
| The Donor Report Builder, the saved report page, its CSV export and its
| print view (contracts §14.3): validated figures only, the finance block
| and every amount only for funding-agreements.view holders, everything
| after Save read from the frozen snapshot.
*/

beforeEach(function () {
    $this->travelTo('2026-11-15 10:00:00');
    $this->moneyHolder = userWithRole('Public Relations Manager', insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Manager'));
    $this->aggregatorOnly = Activity::withoutRecording(fn (): User => User::factory()->create());
    $this->aggregatorOnly->givePermissionTo(['reports.aggregate', 'proposals.view']);
    $this->proposal = donorReportProposal();
    $this->center = donorReportCenter($this->proposal);
    $this->library = LibraryIndicator::factory()->create(['name_en' => 'Children enrolled', 'name_ar' => 'أطفال مسجلون']);
    $this->target = donorReportTarget($this->proposal, $this->center, $this->library, indicator: ['name' => 'Children enrolled']);
    donorReportFigures($this->center, '2026-01', $this->library, [$this->target->id => ['value' => 17]]);

    $agreementId = DonorProposal::query()->where('proposal_id', $this->proposal->id)->value('id');
    Activity::withoutRecording(fn () => TransfersTracking::factory()->received()->create([
        'donor_proposal_id' => $agreementId, 'scheduled_date' => '2026-02-10', 'receive_date' => '2026-02-12',
        'amount_transfered_currency' => 'USD', 'amount_received_currency' => 'USD', 'fees_currency' => 'USD',
        'payment_amount' => 98765.43, 'amount_received' => 98765.43, 'fees' => 12.5, 'net_amount_received' => 98752.93,
    ]));
});

/**
 * A regular donor report of the proposal, saved as the user. The builder page
 * now builds special reports only (2026-12-09), so regular reports are saved
 * through the action, as the agreement page and the seeders do.
 */
function drpSaved(User $user, string $startMonth = '2026-01'): DonorReport
{
    test()->actingAs($user);

    return app(SaveDonorReportSnapshot::class)->handle(test()->proposal, [
        'period_type' => 'quarterly', 'start_month' => $startMonth, 'type' => 'narrative', 'audience' => 'donor', 'due_on' => '2026-12-01',
    ], $user);
}

function drpPage(User $user, DonorReport $report)
{
    return Livewire::actingAs($user)->test('pages::donor-reports.show', ['donorReport' => $report]);
}

test('a report reader without funding-agreements.view sees the figures but no amount', function () {
    drpPage($this->aggregatorOnly, drpSaved($this->moneyHolder))
        ->assertSeeHtml('data-donor-report-snapshot')
        ->assertSeeText('Children enrolled')
        ->assertSeeHtml('data-period-value')
        ->assertDontSeeHtml('data-snapshot-finance')
        ->assertDontSeeText('98,765.43')
        ->assertDontSeeText('98,752.93');
});

test('a money holder sees received, fees and net per currency in a separate block', function () {
    drpPage($this->moneyHolder, drpSaved($this->moneyHolder))
        ->assertSeeHtml('data-snapshot-finance')
        ->assertSeeHtml('data-finance-currency="USD"')
        ->assertSeeText('98,765.43')
        ->assertSeeText('12.50 USD')
        ->assertSeeText('98,752.93');
});

test('months not yet validated raise the completeness warning at the top', function () {
    donorReportFigures($this->center, '2026-02', $this->library, [$this->target->id => ['value' => 5]], MonthlyReportStatus::Submitted);

    drpPage($this->aggregatorOnly, drpSaved($this->aggregatorOnly))
        ->assertSeeHtml('data-completeness-warning')
        ->assertSeeHtml('data-missing-month="'.$this->center->id.'-2026-02"')
        ->assertSeeText(__('donor_reports.states.not_validated'));
});

test('a snapshot frozen before 2026-12-10 names its centers under project_id and still reads on the page and in the CSV', function () {
    donorReportFigures($this->center, '2026-02', $this->library, [$this->target->id => ['value' => 5]], MonthlyReportStatus::Submitted);
    $report = drpSaved($this->moneyHolder);
    $frozen = json_decode(str_replace('"location_id":', '"project_id":', (string) json_encode($report->snapshot)), true);
    DB::table('donor_reports')->where('id', $report->id)->update(['snapshot' => json_encode($frozen)]);
    $centerName = (string) collect($frozen['centers'])->sole()['name'];

    expect(json_encode($frozen))->not->toContain('location_id')
        ->and($frozen['indicators'][0]['centers'][0]['project_id'])->toBe($this->center->id);

    drpPage($this->moneyHolder, $report->fresh())
        ->assertSeeHtml('data-missing-month="'.$this->center->id.'-2026-02"')
        ->assertSeeHtml('data-center-row="'.$this->center->id.'"')
        ->assertSeeText($centerName);

    expect($this->actingAs($this->moneyHolder)->get(route('donor-reports.export', $report))->assertOk()->streamedContent())
        ->toContain($centerName);
});

test('a period without validated data says so and can still be saved', function () {
    $report = drpSaved($this->aggregatorOnly, '2026-07');

    drpPage($this->aggregatorOnly, $report)
        ->assertSeeHtml('data-no-validated-data')
        ->assertSeeText(__('donor_reports.no_validated_data'));

    expect(DonorReport::query()->sole()->period_start->toDateString())->toBe('2026-07-01');
});

test('saving lands on the saved report, read from its snapshot', function () {
    $report = drpSaved($this->aggregatorOnly);

    expect($report->version)->toBe(1)
        ->and($report->snapshot)->not->toHaveKey('finance');

    Livewire::actingAs($this->aggregatorOnly)->test('pages::donor-reports.show', ['donorReport' => $report])
        ->assertSeeText('Children enrolled')
        ->assertSeeHtml('data-report-version>v1<')
        ->assertSeeHtml('data-test="regenerate-donor-report"');
});

test('regenerate adds the next version and keeps the first', function () {
    $report = drpSaved($this->aggregatorOnly);

    Livewire::actingAs($this->aggregatorOnly)->test('pages::donor-reports.show', ['donorReport' => $report])
        ->call('openRegenerate')
        ->assertSet('showRegenerateModal', true)
        ->call('regenerate')
        ->assertRedirect(route('donor-reports.show', DonorReport::query()->where('version', 2)->sole()));

    expect(DonorReport::query()->pluck('version')->all())->toEqualCanonicalizing([1, 2]);
});

test('the saved report opens for its responsible person without money, and for nobody unrelated', function () {
    $responsibleEmployeeId = insertHrEmployee();
    $responsible = userWithRole('Team Member', $responsibleEmployeeId);
    $report = drpSaved($this->moneyHolder);
    $report->update(['responsible_employee_id' => $responsibleEmployeeId]);

    $this->actingAs($responsible)->get(route('donor-reports.show', $report))
        ->assertOk()
        ->assertSee('Children enrolled')
        ->assertDontSee('98,765.43')
        ->assertDontSee('data-snapshot-finance', false)
        ->assertDontSee('data-agreement-link', false)
        ->assertDontSee('data-test="regenerate-donor-report"', false)
        ->assertSee('data-test="submit-donor-report"', false);

    $this->actingAs(userWithRole('Team Member', insertHrEmployee()))->get(route('donor-reports.show', $report))->assertForbidden();
});

test('a regenerate call without reports.aggregate is refused', function () {
    $report = drpSaved($this->aggregatorOnly);
    $viewer = userWithRole('Financial');

    Livewire::actingAs($viewer)->test('pages::donor-reports.show', ['donorReport' => $report])->call('regenerate')->assertForbidden();

    expect(DonorReport::query()->count())->toBe(1);
});

test('the CSV export reads the snapshot with the view permission, finance only for money holders', function () {
    $report = drpSaved($this->moneyHolder);

    $holderCsv = $this->actingAs($this->moneyHolder)->get(route('donor-reports.export', $report))->assertOk()->streamedContent();
    $plainCsv = $this->actingAs($this->aggregatorOnly)->get(route('donor-reports.export', $report))->assertOk()->streamedContent();

    expect($holderCsv)->toContain('Children enrolled')->toContain('98765.43')->toContain('Finance')
        ->and($plainCsv)->toContain('Children enrolled')->not->toContain('98765')->not->toContain('Finance');

    $this->actingAs(userWithRole('Team Member', insertHrEmployee()))->get(route('donor-reports.export', $report))->assertForbidden();

    expect(Route::getRoutes()->getByName('donor-reports.export')->gatherMiddleware())->toContain('throttle:files')
        ->and(Route::getRoutes()->getByName('donor-reports.print')->gatherMiddleware())->toContain('throttle:files');
});

test('the print view is a plain page of the snapshot, finance only for money holders', function () {
    $report = drpSaved($this->moneyHolder);

    $this->actingAs($this->moneyHolder)->get(route('donor-reports.print', $report))
        ->assertOk()
        ->assertSee('data-snapshot-finance', false)
        ->assertDontSee('data-navigation-sidebar', false);

    $this->actingAs($this->aggregatorOnly)->get(route('donor-reports.print', $report))
        ->assertOk()
        ->assertSee('Children enrolled')
        ->assertDontSee('data-snapshot-finance', false)
        ->assertDontSee('98,765.43');
});

test('the saved report page runs a fixed number of queries however many centers it holds', function () {
    $count = function (int $centers): int {
        $proposal = donorReportProposal();
        $library = LibraryIndicator::factory()->create();

        for ($i = 0; $i < $centers; $i++) {
            $center = donorReportCenter($proposal);
            $target = donorReportTarget($proposal, $center, $library);
            donorReportFigures($center, '2026-01', $library, [$target->id => ['value' => 3]]);
        }

        test()->actingAs($this->aggregatorOnly);
        $report = app(SaveDonorReportSnapshot::class)->handle($proposal, [
            'period_type' => 'quarterly', 'start_month' => '2026-01', 'type' => 'narrative', 'audience' => 'donor', 'due_on' => '2026-12-01',
        ], $this->aggregatorOnly);

        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get(route('donor-reports.show', $report))->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count(1); // warm the per-request lookups

    expect($count(10))->toBe($count(2));
});

/*
| Page review, 6 Nov 2026: the report page said neither its donor nor its
| proposal, linked "Reports" to the builder, and nobody could name its
| responsible. (The old builder's own tests were replaced by
| SpecialDonorReportBuilderPageTest on 2026-12-09, with the owner's OK.)
*/

test('the report page names its donor and proposal and leads back to the Report Tracker, or to the Desk for someone who may not open it', function () {
    $report = drpSaved($this->aggregatorOnly);
    $tracker = 'href="'.e(route('active-reports.index', ['kind' => 'donor'])).'"';
    // The page's own markup, without the side menu (which rightly links to the builder).
    $page = fn (User $user): string => Livewire::actingAs($user)->test('pages::donor-reports.show', ['donorReport' => $report])->html();

    expect($page($this->moneyHolder))
        ->toContain('data-report-owner')
        ->toContain(e($this->proposal->name))
        ->toContain($tracker)
        ->not->toContain('href="'.route('donor-reports.compose').'"');

    expect($this->aggregatorOnly->can('reports.view'))->toBeFalse()
        ->and($page($this->aggregatorOnly))->not->toContain($tracker)->toContain('href="'.e(route('dashboard')).'"');
});

test('the builder leads back to the Report Tracker, or to the Desk for someone who may not open it', function () {
    $tracker = 'href="'.e(route('active-reports.index', ['kind' => 'donor'])).'"';

    expect(Livewire::actingAs($this->moneyHolder)->test('pages::donor-reports.compose')->html())->toContain($tracker)
        ->and(Livewire::actingAs($this->aggregatorOnly)->test('pages::donor-reports.compose')->html())->not->toContain($tracker)->toContain('href="'.e(route('dashboard')).'"');
});

test('a report compiler names who delivers a report, and only an active employee', function () {
    $report = drpSaved($this->aggregatorOnly);
    $employeeId = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Writer');
    $inactiveId = insertHrEmployee(firstNameEn: 'Old', lastNameEn: 'Hand', isActive: false);

    Livewire::actingAs($this->aggregatorOnly)->test('pages::donor-reports.show', ['donorReport' => $report])
        ->call('openAssign')
        ->set('responsibleEmployeeId', (string) $inactiveId)
        ->call('assign')
        ->assertHasErrors(['responsibleEmployeeId' => __('donor_reports.responsible_inactive')])
        ->set('responsibleEmployeeId', (string) $employeeId)
        ->call('assign')
        ->assertHasNoErrors()
        ->assertSet('showAssignModal', false);

    expect($report->fresh()->responsible_employee_id)->toBe($employeeId);
});

test('nobody names a responsible without the right, nor on a submitted report', function () {
    $report = drpSaved($this->aggregatorOnly);
    $viewer = User::factory()->create();
    $viewer->givePermissionTo('funding-agreements.view');

    Livewire::actingAs($viewer)->test('pages::donor-reports.show', ['donorReport' => $report])
        ->assertDontSeeHtml('data-test="assign-responsible"')
        ->call('openAssign')
        ->assertForbidden();

    $report->forceFill(['submitted_on' => '2026-11-14'])->saveQuietly();

    Livewire::actingAs($this->aggregatorOnly)->test('pages::donor-reports.show', ['donorReport' => $report->fresh()])
        ->call('openAssign')
        ->assertForbidden();
});
