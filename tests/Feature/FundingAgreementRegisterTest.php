<?php

use App\Enums\ArStatus;
use App\Enums\Currency;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\FundingAgreementInstallment;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\TransfersTracking;
use App\Models\User;
use App\Support\AgreementHealth;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-06-15 09:00:00');
    $this->user = User::factory()->role('Financial')->create();
});

/**
 * The funding agreements page as the finance manager opens it.
 *
 * @param  array<string, string>  $query
 */
function agreementRegister(array $query = []): Testable
{
    return Livewire::actingAs(test()->user)->withQueryParams($query)->test('pages::funding-agreements.index');
}

/**
 * A tranche in the agreement's own currency.
 *
 * @param  array<string, mixed>  $attributes
 */
function registerTranche(DonorProposal $agreement, array $attributes): TransfersTracking
{
    // Every transfer pays an installment: unless one is given, schedule one for exactly this transfer.
    $attributes['installment_id'] ??= FundingAgreementInstallment::factory()->create([
        'funding_agreement_id' => $agreement->id,
        'sequence' => FundingAgreementInstallment::query()->where('funding_agreement_id', $agreement->id)->max('sequence') + 1,
        'amount' => $attributes['payment_amount'] ?? '100.00',
        'currency' => $attributes['amount_transfered_currency'] ?? $agreement->currency,
        'scheduled_date' => $attributes['scheduled_date'] ?? '2026-06-15',
    ])->id;

    return TransfersTracking::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'amount_transfered_currency' => $agreement->currency,
        'amount_received_currency' => $agreement->currency,
        'transfer_date' => null,
        'receive_date' => null,
        'ar_status' => ArStatus::Pending,
        ...$attributes,
    ]);
}

/**
 * 1,000 USD: 400 received (390 net), 200 overdue, 100 upcoming, 50 in transit.
 */
function registerMixedAgreement(string $proposalName = 'Mixed Proposal'): DonorProposal
{
    $agreement = DonorProposal::factory()->create([
        'proposal_id' => Proposal::factory()->create(['name' => $proposalName])->id,
        'budget' => '1000.00',
        'currency' => Currency::Usd,
    ]);

    registerTranche($agreement, ['payment_amount' => '400.00', 'net_amount_received' => '390.00', 'ar_status' => ArStatus::Received, 'scheduled_date' => '2026-05-15', 'transfer_date' => '2026-05-15', 'receive_date' => '2026-05-20']);
    registerTranche($agreement, ['payment_amount' => '200.00', 'scheduled_date' => '2026-06-05']);
    registerTranche($agreement, ['payment_amount' => '100.00', 'scheduled_date' => '2026-06-25']);
    registerTranche($agreement, ['payment_amount' => '50.00', 'scheduled_date' => '2026-06-14', 'transfer_date' => '2026-06-14']);

    return $agreement;
}

test('a register row carries the budget, what landed and what is next, and leaves the rest to the agreement page', function () {
    $agreement = registerMixedAgreement();

    $page = agreementRegister()
        ->assertSet('view', 'table')
        ->assertSeeHtml('data-register')
        ->assertDontSeeHtml('data-calendar')
        ->assertSeeHtml('data-agreement-row="'.$agreement->id.'"')
        // The budget with its currency, what landed with its share, and the next date.
        ->assertSeeHtml('data-cell="amount"')
        ->assertSeeHtml('data-cell="received_share"')
        ->assertSeeHtml('data-cell="next_due"')
        ->assertSee('1,000.00')
        ->assertSee('390.00')
        ->assertSee('39%')
        // Every other figure moved to the agreement's own page.
        ->assertDontSeeHtml('data-cell="scheduled"')
        ->assertDontSeeHtml('data-cell="in_transit"')
        ->assertDontSeeHtml('data-cell="overdue"')
        ->assertDontSeeHtml('data-cell="unscheduled"')
        ->assertDontSeeHtml('data-cell="outstanding"')
        ->assertDontSeeHtml('data-cell="tranches"')
        ->assertDontSeeHtml('data-cell="reports"');

    $row = $page->instance()->rows->first();

    // They are still read and still right; they are simply not printed here.

    expect((float) $row->money_scheduled)->toBe(750.0)
        ->and((float) $row->money_received)->toBe(390.0)
        ->and((float) $row->money_in_transit)->toBe(50.0)
        ->and((float) $row->money_overdue)->toBe(200.0)
        ->and((float) $row->money_upcoming)->toBe(100.0)
        ->and((float) $row->money_unscheduled)->toBe(250.0)
        ->and((float) $row->money_outstanding)->toBe(600.0)
        ->and((int) $row->money_tranches)->toBe(4)
        ->and($row->money_next_due)->toBe('2026-06-05');
});

test('the overview view shows the calendar instead of the table', function () {
    registerMixedAgreement();

    agreementRegister()
        ->set('view', 'overview')
        ->assertSeeHtml('data-calendar')
        ->assertDontSeeHtml('data-register');
});

test('totals are kept per currency and add up to the rows shown', function () {
    registerMixedAgreement();
    DonorProposal::factory()->create(['budget' => '500.00', 'currency' => Currency::Eur]);
    DonorProposal::factory()->create(['budget' => '2000.00', 'currency' => Currency::Usd]);

    $page = agreementRegister();
    $totals = $page->instance()->totals->keyBy('currency');

    expect($totals->keys()->all())->toBe(['EUR', 'USD'])
        ->and($totals['USD'])->toMatchArray([
            'agreements' => 2,
            'budget' => 3000.0,
            'scheduled' => 750.0,
            'received' => 390.0,
            'in_transit' => 50.0,
            'overdue' => 200.0,
            'unscheduled' => 2250.0,
            'outstanding' => 2600.0,
        ])
        ->and($totals['EUR']['budget'])->toBe(500.0);

    $page->assertDontSeeHtml('data-register-total=')->assertSeeHtml('data-totals-currency="USD"')
        ->assertSeeHtml('data-totals-currency="EUR"')
        ->assertDontSee('3,500.00');

    // A status narrows the rows, and the totals follow the rows.
    $page->call('toggleStage', 'overdue');

    expect($page->instance()->totals->firstWhere('currency', 'USD')['budget'])->toBe(1000.0);
});

test('the flags and the budget range narrow the rows', function () {
    $mixed = registerMixedAgreement('Mixed Proposal');
    $empty = DonorProposal::factory()->create(['budget' => '90000.00', 'currency' => Currency::Usd]);
    $reporting = DonorProposal::factory()->create(['budget' => '300.00', 'currency' => Currency::Usd]);
    DonorReport::factory()->create(['donor_proposal_id' => $reporting->id, 'due_on' => '2026-06-01']);
    registerTranche($reporting, ['payment_amount' => '300.00', 'net_amount_received' => null, 'ar_status' => ArStatus::Received, 'scheduled_date' => '2026-05-01']);
    registerTranche($reporting, ['payment_amount' => '10.00', 'amount_transfered_currency' => Currency::Eur, 'scheduled_date' => '2026-07-01']);

    $ids = fn (Testable $page): array => $page->instance()->rows->pluck('id')->sort()->values()->all();

    expect($ids(agreementRegister()->call('toggleFlag', 'report_overdue')))->toBe([$reporting->id])
        ->and($ids(agreementRegister()->call('toggleFlag', 'net_missing')))->toBe([$reporting->id])
        ->and($ids(agreementRegister()->call('toggleFlag', 'other_currency')))->toBe([$reporting->id])
        ->and($ids(agreementRegister()->call('toggleFlag', 'no_tranches')))->toBe([$empty->id])
        ->and($ids(agreementRegister()->set('min', '50000')))->toBe([$empty->id])
        ->and($ids(agreementRegister()->set('max', '500')))->toBe([$reporting->id])
        ->and($ids(agreementRegister()->set('min', '500')->set('max', '5000')))->toBe([$mixed->id]);

    agreementRegister()->call('toggleFlag', 'no_tranches')->call('toggleFlag', 'no_tranches')->assertSet('flag', '');
});

test('choosing a year adds that year beside the lifetime figures and hides agreements with nothing in it', function () {
    $agreement = DonorProposal::factory()->create(['budget' => '1000.00', 'currency' => Currency::Usd]);
    registerTranche($agreement, ['payment_amount' => '300.00', 'net_amount_received' => '300.00', 'ar_status' => ArStatus::Received, 'scheduled_date' => '2025-11-01', 'transfer_date' => '2025-12-20', 'receive_date' => '2026-01-10']);
    registerTranche($agreement, ['payment_amount' => '400.00', 'scheduled_date' => '2026-09-01']);

    $elsewhere = DonorProposal::factory()->create(['budget' => '500.00', 'currency' => Currency::Usd]);
    registerTranche($elsewhere, ['payment_amount' => '500.00', 'scheduled_date' => '2024-03-01']);

    $page = agreementRegister()->set('year', '2026');
    $row = $page->instance()->rows->sole();

    expect($row->id)->toBe($agreement->id)
        ->and((float) $row->money_scheduled)->toBe(700.0)
        ->and((float) $row->money_due_in_year)->toBe(400.0)
        ->and((float) $row->money_received_in_year)->toBe(300.0);

    $page->assertSee('Due in 2026')->assertSee('Received in 2026')->assertSee('Outstanding');

    // 2025: the tranche was due that year but landed in the next.
    $earlier = agreementRegister()->set('year', '2025')->instance()->rows->sole();

    expect((float) $earlier->money_due_in_year)->toBe(300.0)
        ->and((float) $earlier->money_received_in_year)->toBe(0.0);
});

test('year only recalculates every tranche figure for that year and drops the whole-agreement columns', function () {
    $agreement = DonorProposal::factory()->create(['budget' => '1000.00', 'currency' => Currency::Usd]);
    registerTranche($agreement, ['payment_amount' => '300.00', 'net_amount_received' => '300.00', 'ar_status' => ArStatus::Received, 'scheduled_date' => '2025-11-01', 'transfer_date' => '2025-12-20', 'receive_date' => '2026-01-10']);
    registerTranche($agreement, ['payment_amount' => '400.00', 'scheduled_date' => '2026-09-01']);

    $page = agreementRegister()->set('year', '2026')->set('figures', 'year');
    $row = $page->instance()->rows->sole();

    expect((float) $row->money_scheduled)->toBe(400.0)
        ->and((float) $row->money_received)->toBe(0.0)
        ->and((int) $row->money_tranches)->toBe(1)
        ->and((float) $page->instance()->totals->sole()['scheduled'])->toBe(400.0);

    $page->assertSee('Budget (whole agreement)')
        ->assertDontSee('Outstanding')
        ->assertDontSee('Due in 2026');

    // The mode means nothing without a year.
    agreementRegister()->set('figures', 'year')->assertSet('figures', 'lifetime');
});

test('the table opens most urgent first and a heading sorts inside each currency', function () {
    $late = DonorProposal::factory()->create(['budget' => '100.00', 'currency' => Currency::Usd]);
    registerTranche($late, ['payment_amount' => '100.00', 'scheduled_date' => '2026-05-01']);
    $soon = DonorProposal::factory()->create(['budget' => '900.00', 'currency' => Currency::Usd]);
    registerTranche($soon, ['payment_amount' => '900.00', 'scheduled_date' => '2026-07-01']);
    $quiet = DonorProposal::factory()->create(['budget' => '500.00', 'currency' => Currency::Eur]);

    $ids = fn (Testable $page): array => $page->instance()->rows->pluck('id')->all();

    $page = agreementRegister();
    expect($ids($page))->toBe([$late->id, $soon->id, $quiet->id]);

    $page->call('sortRegister', 'budget');
    expect($ids($page))->toBe([$quiet->id, $soon->id, $late->id]);

    $page->call('sortRegister', 'budget')->assertSet('sortDir', 'asc');
    expect($ids($page))->toBe([$quiet->id, $late->id, $soon->id]);
});

test('values typed into the address bar fall back to the defaults', function () {
    registerMixedAgreement();

    agreementRegister([
        'view' => 'cards', 'stage' => 'lost', 'flag' => 'x', 'currency' => 'GBP', 'donor' => '1;2',
        'min' => 'lots', 'max' => '-1', 'year' => '20x6', 'figures' => 'decade', 'sortBy' => 'password', 'perPage' => '9999',
    ])
        ->assertSet('view', 'table')
        ->assertSet('stage', '')
        ->assertSet('flag', '')
        ->assertSet('currency', '')
        ->assertSet('donor', '')
        ->assertSet('min', '')
        ->assertSet('max', '')
        ->assertSet('year', '')
        ->assertSet('figures', 'lifetime')
        ->assertSet('sortBy', '')
        ->assertSet('perPage', '')
        ->assertOk();
});

test('reset filters clears every filter and keeps the view and the sort', function () {
    registerMixedAgreement();

    agreementRegister()
        ->set('view', 'overview')
        ->call('sortRegister', 'budget')
        ->set('currency', 'USD')
        ->set('year', '2026')
        ->set('min', '10')
        ->call('toggleStage', 'overdue')
        ->call('toggleFlag', 'net_missing')
        ->call('clearFilters')
        ->assertSet('currency', '')
        ->assertSet('year', '')
        ->assertSet('min', '')
        ->assertSet('stage', '')
        ->assertSet('flag', '')
        ->assertSet('view', 'overview')
        ->assertSet('sortBy', 'budget');
});

test('a row opens its agreement from the eye button and links its donor and proposal', function () {
    $agreement = registerMixedAgreement();

    agreementRegister()
        ->assertSeeHtml('href="'.route('funding-agreements.show', $agreement).'"')
        ->assertSeeHtml('href="'.route('donors.show', $agreement->donor).'"')
        ->assertSeeHtml('href="'.route('proposals.show', $agreement->proposal).'"')
        // The tranche count column went: the agreement's own page carries the
        // link into the transfers ledger, beside the tranches themselves.
        ->assertDontSeeHtml('href="'.route('transfers.index', ['agreement' => $agreement->id]).'"');
});

test('a viewer without the update permission gets the table with no edit buttons', function () {
    $viewer = User::factory()->role('Managers')->create()->givePermissionTo('funding-agreements.view');
    $agreement = registerMixedAgreement();

    Livewire::actingAs($viewer)->test('pages::funding-agreements.index')
        ->assertSeeHtml('data-agreement-row="'.$agreement->id.'"')
        ->assertDontSeeHtml('data-test="edit-agreement-'.$agreement->id.'"')
        ->assertDontSeeHtml('data-test="create-agreement-button"');
});

test('the export holds every filtered agreement with plain numbers', function () {
    $agreement = registerMixedAgreement('Water Response');
    $agreement->donor->update(['name' => 'Alpha Fund']);
    $agreement->update(['external_project_number' => 'AF-01']);
    DonorProposal::factory()->count(30)->create(['currency' => Currency::Usd, 'budget' => '10.00']);
    DonorProposal::factory()->create(['currency' => Currency::Eur]);

    $page = agreementRegister()
        ->set('currency', 'USD')
        ->call('sortRegister', 'budget')
        ->call('exportCsv')
        ->assertFileDownloaded('funding-agreements-2026-06-15.csv');

    $csv = downloadedCsv($page);

    expect($csv)->toHaveCount(32)
        ->and($csv[0][0])->toBe('Donor')
        ->and($csv[1][0])->toBe('Alpha Fund')
        ->and($csv[1][1])->toBe('Water Response')
        ->and($csv[1][3])->toBe('AF-01')
        ->and($csv[1][4])->toBe('USD')
        ->and($csv[1][5])->toBe('1000.00')
        ->and($csv[1][6])->toBe('750.00')
        ->and($csv[1][7])->toBe('390.00')
        ->and($csv[1][8])->toBe('39')
        ->and($csv[1][13])->toBe('600.00')
        ->and($csv[1][14])->toBe('2026-06-05')
        ->and($csv[1][15])->toBe('4');
});

test('exporting needs the funding agreements view permission', function () {
    registerMixedAgreement();

    Livewire::actingAs(User::factory()->create())
        ->test('pages::funding-agreements.index')
        ->call('exportCsv')
        ->assertForbidden();
});

test('the agreement form is rendered only while its modal is open', function () {
    agreementRegister()
        ->assertDontSeeHtml('wire:model="budget"')
        ->call('openAgreementCreate')
        ->assertSeeHtml('wire:model="budget"');
});

test('every agreement falls into exactly one of the three headline states', function () {
    // Needs attention: a tranche past its date and unsent.
    $late = DonorProposal::factory()->create(['budget' => '100.00', 'currency' => Currency::Usd]);
    registerTranche($late, ['payment_amount' => '100.00', 'scheduled_date' => '2026-05-01']);

    // Needs attention: a tranche that failed.
    $failed = DonorProposal::factory()->create(['budget' => '200.00', 'currency' => Currency::Usd]);
    registerTranche($failed, ['payment_amount' => '200.00', 'scheduled_date' => '2026-07-01', 'ar_status' => ArStatus::Failed]);

    // Needs attention: an unsubmitted donor report past its due date.
    $reporting = DonorProposal::factory()->create(['budget' => '300.00', 'currency' => Currency::Usd]);
    registerTranche($reporting, ['payment_amount' => '300.00', 'scheduled_date' => '2026-09-01']);
    DonorReport::factory()->create(['donor_proposal_id' => $reporting->id, 'due_on' => '2026-06-01', 'submitted_on' => null]);

    // On track: scheduled ahead, nothing late.
    $moving = DonorProposal::factory()->create(['budget' => '400.00', 'currency' => Currency::Usd]);
    registerTranche($moving, ['payment_amount' => '400.00', 'scheduled_date' => '2026-08-01']);

    // Not started: signed, no tranche under it.
    $idle = DonorProposal::factory()->create(['budget' => '500.00', 'currency' => Currency::Usd]);

    $page = agreementRegister();
    $ids = fn (Testable $page): array => $page->instance()->rows->pluck('id')->sort()->values()->all();

    expect($page->instance()->healthCounts)->toBe(['attention' => 3, 'moving' => 1, 'not_started' => 1])
        ->and($ids(agreementRegister()->call('toggleHealth', 'attention')))->toBe(collect([$late, $failed, $reporting])->pluck('id')->sort()->values()->all())
        ->and($ids(agreementRegister()->call('toggleHealth', 'moving')))->toBe([$moving->id])
        ->and($ids(agreementRegister()->call('toggleHealth', 'not_started')))->toBe([$idle->id]);

    // The three counts add up to every agreement, so none is counted twice or left out.
    expect(array_sum($page->instance()->healthCounts))->toBe(DonorProposal::count());

    // The badge a row renders agrees with the filter that selects it.
    foreach ($page->instance()->rows as $row) {
        expect(AgreementHealth::of($row))->toBe(match ($row->id) {
            $moving->id => 'moving',
            $idle->id => 'not_started',
            default => 'attention',
        });
    }

    // Pressing the same figure again clears it.
    agreementRegister()->call('toggleHealth', 'attention')->call('toggleHealth', 'attention')->assertSet('health', '');

    // A state typed into the address bar that is not one of the three is dropped.
    agreementRegister(['health' => 'whatever'])->assertSet('health', '')->assertOk();
});

test('the table opens with what needs a person first, then what is running, then what has not started', function () {
    $idle = DonorProposal::factory()->create(['budget' => '500.00', 'currency' => Currency::Usd]);
    $moving = DonorProposal::factory()->create(['budget' => '400.00', 'currency' => Currency::Usd]);
    registerTranche($moving, ['payment_amount' => '400.00', 'scheduled_date' => '2026-08-01']);
    // Failed money leaves no next due date, so only the urgency rank can lift it.
    $failed = DonorProposal::factory()->create(['budget' => '200.00', 'currency' => Currency::Usd]);
    registerTranche($failed, ['payment_amount' => '200.00', 'scheduled_date' => '2026-07-01', 'ar_status' => ArStatus::Failed]);

    expect(agreementRegister()->instance()->rows->pluck('id')->all())
        ->toBe([$failed->id, $moving->id, $idle->id]);
});

test('a register page holds twenty-five agreements, not five', function () {
    DonorProposal::factory()->count(30)->create(['currency' => Currency::Usd, 'budget' => '10.00']);

    $page = agreementRegister();

    expect($page->instance()->rows->perPage())->toBe(25)
        ->and($page->instance()->rows->count())->toBe(25);

    $page->set('perPage', '50');

    expect($page->instance()->rows->count())->toBe(30);
});

test('a currency line prints three figures while nothing is wrong, and its alarms only when there are some', function () {
    // Healthy: a tranche due ahead, nothing late, nothing failed.
    $healthy = DonorProposal::factory()->create(['budget' => '1000.00', 'currency' => Currency::Usd]);
    registerTranche($healthy, ['payment_amount' => '400.00', 'net_amount_received' => '400.00', 'ar_status' => ArStatus::Received, 'scheduled_date' => '2026-05-01', 'transfer_date' => '2026-05-01', 'receive_date' => '2026-05-02']);
    registerTranche($healthy, ['payment_amount' => '600.00', 'scheduled_date' => '2026-08-01']);

    agreementRegister()
        ->assertSeeHtml('data-total="budget"')
        ->assertSeeHtml('data-total="received"')
        ->assertSeeHtml('data-total="outstanding"')
        // Scheduled, in transit and not scheduled left the line: they are on the agreement page.
        ->assertDontSeeHtml('data-total="scheduled"')
        ->assertDontSeeHtml('data-total="in_transit"')
        ->assertDontSeeHtml('data-total="unscheduled"')
        // Nothing is late or failed, so neither alarm is printed.
        ->assertDontSeeHtml('data-total="overdue"')
        ->assertDontSeeHtml('data-total="failed"');

    // Once money is late and money has failed, both alarms appear.
    registerTranche($healthy, ['payment_amount' => '50.00', 'scheduled_date' => '2026-05-20']);
    registerTranche($healthy, ['payment_amount' => '70.00', 'scheduled_date' => '2026-05-25', 'ar_status' => ArStatus::Failed]);

    agreementRegister()
        ->assertSeeHtml('data-total="overdue"')
        ->assertSeeHtml('data-total="failed"');
});

test('the register is sized for the columns it actually has, so it does not scroll sideways', function () {
    registerMixedAgreement();

    // register-2xl forces min-width:104rem — the width fourteen money columns
    // needed. Six columns fit in register-sm (56rem), which also lets the
    // heading row stick: sticky cannot work inside an overflow box.
    agreementRegister()
        ->assertSeeHtml('register-sm')
        ->assertDontSeeHtml('register-2xl');
});

test('a late installment puts an agreement under needs attention, even before any transfer is recorded', function () {
    // Late: due 1 May, nothing sent toward it.
    $late = DonorProposal::factory()->create(['budget' => '100.00', 'currency' => Currency::Usd]);
    FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $late->id, 'amount' => '100.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-05-01']);

    // Paid: due 1 May, a sent transfer covers it.
    $paid = DonorProposal::factory()->create(['budget' => '100.00', 'currency' => Currency::Usd]);
    $paidInstallment = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $paid->id, 'amount' => '100.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-05-01']);
    registerTranche($paid, ['payment_amount' => '100.00', 'scheduled_date' => '2026-05-01', 'transfer_date' => '2026-05-02', 'installment_id' => $paidInstallment->id]);

    // On track: an installment still to come and no transfer.
    $ahead = DonorProposal::factory()->create(['budget' => '100.00', 'currency' => Currency::Usd]);
    FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $ahead->id, 'amount' => '100.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-09-01']);

    $page = agreementRegister();
    $rows = $page->instance()->rows->keyBy('id');

    expect(AgreementHealth::of($rows[$late->id]))->toBe('attention')
        ->and(AgreementHealth::of($rows[$paid->id]))->not->toBe('attention')
        ->and(AgreementHealth::of($rows[$ahead->id]))->toBe('moving')
        ->and($rows[$ahead->id]->money_next_due)->toBe('2026-09-01')
        ->and(agreementRegister()->call('toggleHealth', 'attention')->instance()->rows->pluck('id')->all())->toBe([$late->id])
        ->and(agreementRegister()->call('toggleHealth', 'moving')->instance()->rows->pluck('id')->sort()->values()->all())->toBe([$paid->id, $ahead->id])
        ->and(array_sum($page->instance()->healthCounts))->toBe(DonorProposal::count());
});

test('an unpaid installment shows on the Desk agenda, a paid one does not', function () {
    $agreement = DonorProposal::factory()->create(['budget' => '200.00', 'currency' => Currency::Usd]);
    $unpaid = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $agreement->id, 'sequence' => 1, 'amount' => '100.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-06-01']);
    $paid = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $agreement->id, 'sequence' => 2, 'amount' => '100.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-06-05']);
    registerTranche($agreement, ['payment_amount' => '100.00', 'scheduled_date' => '2026-06-05', 'transfer_date' => '2026-06-05', 'installment_id' => $paid->id]);

    $keys = Livewire::actingAs($this->user)->test('desk.panels.overdue', ['size' => 'L'])->instance()->overdueItems->pluck('key');

    expect($keys)->toContain('installment-'.$unpaid->id)
        ->not->toContain('installment-'.$paid->id);
});

test('not scheduled is what the installments leave uncovered, whatever transfers exist', function () {
    // 1,000 budget, 600 in installments, a 900 transfer recorded: 400 is still not scheduled.
    $partly = DonorProposal::factory()->create(['budget' => '1000.00', 'currency' => Currency::Usd]);
    $installment = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $partly->id, 'amount' => '600.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-09-01']);
    registerTranche($partly, ['payment_amount' => '900.00', 'scheduled_date' => '2026-09-01', 'installment_id' => $installment->id]);

    // Overscheduled on a separate agreement, with no transfer yet.
    $full = DonorProposal::factory()->create(['budget' => '500.00', 'currency' => Currency::Usd]);
    FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $full->id, 'amount' => '650.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-09-01']);

    $page = agreementRegister();
    $usd = $page->instance()->totals->firstWhere('currency', 'USD');

    expect($usd['scheduled'])->toBe(1250.0)
        ->and($usd['unscheduled'])->toBe(400.0)
        ->and($partly->fresh()->unscheduledInInstallments())->toBe(400.0)
        ->and($full->fresh()->unscheduledInInstallments())->toBe(0.0);

    $ledger = $page->instance()->ledger->sole();
    expect($ledger)->toMatchArray(['scheduled' => 1250.0, 'unscheduled' => 400.0, 'overscheduled' => 150.0]);

    $page->call('toggleStage', 'unscheduled');
    expect($page->instance()->rows->pluck('id')->all())->toBe([$partly->id]);
});

test('the register and calendar show installments due in the selected year before a transfer is recorded', function () {
    $agreement = DonorProposal::factory()->create(['budget' => '1000.00', 'currency' => Currency::Usd]);
    $locations = ProposalLocation::factory()->count(2)->for($agreement->proposal)->create();
    $installment = FundingAgreementInstallment::factory()->for($agreement, 'agreement')->create([
        'amount' => '600.00',
        'currency' => Currency::Usd,
        'scheduled_date' => '2027-09-01',
    ]);

    $page = agreementRegister();
    expect($page->instance()->agreementYearOptions)->toContain(2027);

    $page->set('year', '2027');
    $row = $page->instance()->rows->sole();

    expect($row->id)->toBe($agreement->id)
        ->and((float) $row->money_due_in_year)->toBe(600.0)
        ->and($row->money_next_due)->toBe('2027-09-01');

    $page->set('figures', 'year')
        ->set('view', 'overview')
        ->assertSeeHtml('data-installment-payment="installment-'.$installment->id.'"')
        ->assertSee(route('projects.show', $locations->last()), false);

    expect($page->instance()->calendar['inflow']['USD']['months']['2027-09']['pending'])->toBe(600.0);
});

test('the calendar forecasts the unpaid balance on the installment date', function () {
    $agreement = DonorProposal::factory()->create(['budget' => '600.00', 'currency' => Currency::Usd]);
    $installment = FundingAgreementInstallment::factory()->for($agreement, 'agreement')->create([
        'amount' => '600.00',
        'currency' => Currency::Usd,
        'scheduled_date' => '2026-09-01',
    ]);
    registerTranche($agreement, ['payment_amount' => '200.00', 'scheduled_date' => '2026-06-01', 'transfer_date' => '2026-06-01', 'installment_id' => $installment->id]);
    registerTranche($agreement, ['payment_amount' => '300.00', 'scheduled_date' => '2026-08-01', 'installment_id' => $installment->id]);

    $page = agreementRegister()->set('view', 'overview');
    $forecast = $page->instance()->calendar['inflow']['USD']['months'];

    expect($forecast['2026-09']['pending'])->toBe(400.0)
        ->and($forecast)->not->toHaveKey('2026-08')
        ->and($page->instance()->ledger->sole())->toMatchArray(['upcoming' => 400.0, 'inTransit' => 200.0]);
});
