<?php

use App\Actions\FundingAgreements\SaveAgreementInstallments;
use App\Enums\ArStatus;
use App\Enums\Currency;
use App\Events\FundingAgreementRecorded;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\Proposal;
use App\Models\TransfersTracking;
use App\Support\Tranches;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function agreementForExpectedTransfers(): DonorProposal
{
    return DonorProposal::factory()->for(Proposal::factory()->running(), 'proposal')->create([
        'budget' => '3000.00',
        'currency' => Currency::Eur,
    ]);
}

test('adding an installment and recording the agreement again preserve an existing transfer', function () {
    $agreement = agreementForExpectedTransfers();
    FundingAgreementInstallment::factory()->create([
        'funding_agreement_id' => $agreement->id,
        'amount' => '1000.00',
        'scheduled_date' => '2026-02-15',
    ]);
    $transfer = TransfersTracking::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'payment_amount' => '1000.00',
        'amount_transfered_currency' => Currency::Eur,
        'scheduled_date' => '2026-02-15',
    ]);
    $original = $transfer->refresh()->getAttributes();
    $this->actingAs(userWithRole('Financial'));

    app(SaveAgreementInstallments::class)->handle($agreement, [
        ['sequence' => 1, 'amount' => '1000.00', 'currency' => 'EUR', 'scheduled_date' => '2026-02-15'],
        ['sequence' => 2, 'amount' => '2000.00', 'currency' => 'EUR', 'scheduled_date' => '2026-06-15'],
    ]);
    event(new FundingAgreementRecorded($agreement->id, $agreement->proposal_id, null));
    event(new FundingAgreementRecorded($agreement->id, $agreement->proposal_id, null));

    expect($agreement->installments()->count())->toBe(2)
        ->and($agreement->transfers()->sole()->is($transfer))->toBeTrue()
        ->and($transfer->fresh()->getAttributes())->toBe($original);
});

test('state and timing agree that a sent transfer is in transit until it has arrived', function () {
    $this->travelTo('2026-07-20 10:00:00');
    $agreement = agreementForExpectedTransfers();
    $installment = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $agreement->id]);
    $make = fn (array $attributes) => TransfersTracking::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'installment_id' => $installment->id,
        'amount_transfered_currency' => Currency::Eur,
        'amount_received' => null,
        'net_amount_received' => null,
        ...$attributes,
    ]);

    $make(['scheduled_date' => '2026-07-10', 'transfer_date' => '2026-07-10']);
    $make(['scheduled_date' => '2026-07-10', 'transfer_date' => '2026-07-10', 'arrival_date' => '2026-07-14']);
    $make(['scheduled_date' => '2026-07-01']);
    $make(['scheduled_date' => '2026-08-01']);
    $make(['scheduled_date' => '2026-06-01', 'transfer_date' => '2026-06-01', 'arrival_date' => '2026-06-03', 'receive_date' => '2026-06-05', 'ar_status' => ArStatus::Received, 'net_amount_received' => '900.00']);
    $make(['scheduled_date' => '2026-06-01', 'ar_status' => ArStatus::Failed]);

    $inPhp = TransfersTracking::query()->get()->groupBy(fn (TransfersTracking $transfer): string => $transfer->state())->map->count()->sortKeys()->all();
    $inSql = collect(TransfersTracking::STATES)
        ->mapWithKeys(fn (string $state): array => [$state => TransfersTracking::query()->whereRaw(TransfersTracking::stateSql($state))->count()])
        ->filter()->sortKeys()->all();

    expect($inSql)->toBe($inPhp)->toBe(['failed' => 1, 'late' => 1, 'received' => 1, 'transit' => 2, 'upcoming' => 1]);

    $timing = fn (?string $arrival = null): ?string => Tranches::timing(
        TransfersTracking::query()->where('transfer_date', '2026-07-10')->where('arrival_date', $arrival)->sole(),
    );

    expect($timing())->toBe(trans_choice('transfers.in_transit_for_count_days', 10, ['count' => 10]))
        ->and($timing('2026-07-14'))->toBe(trans_choice('transfers.in_transit_for_count_days', 4, ['count' => 4]));
});

test('the transfer form validates sent <= arrived <= received on the field that breaks the order', function () {
    $this->travelTo('2026-07-20 10:00:00');
    $agreement = agreementForExpectedTransfers();
    $installment = FundingAgreementInstallment::factory()->create([
        'funding_agreement_id' => $agreement->id,
        'amount' => '100.00',
        'scheduled_date' => '2026-07-10',
    ]);
    $user = userWithRole('Financial');
    $form = fn () => Livewire::actingAs($user)->test('pages::transfers.index')
        ->call('openTransferCreate', $agreement->id, $installment->id)
        ->set('paymentAmount', '100')
        ->set('transferArStatus', 'received')
        ->set('netAmountReceived', '90');

    $form()->set('transferDate', '2026-07-10')->set('arrivalDate', '2026-07-05')->set('receiveDate', '2026-07-12')
        ->call('saveTransfer')
        ->assertHasErrors(['arrivalDate'])
        ->assertSee(__('funding_agreements.arrival_before_transfer'));

    $form()->set('transferDate', '2026-07-10')->set('arrivalDate', '2026-07-14')->set('receiveDate', '2026-07-12')
        ->call('saveTransfer')
        ->assertHasErrors(['receiveDate'])
        ->assertSee(__('funding_agreements.transfer_dates_order'));

    $form()->set('arrivalDate', '2026-07-14')->set('receiveDate', '2026-07-15')
        ->call('saveTransfer')
        ->assertHasErrors(['transferDate']);

    $form()->set('transferDate', '2026-07-10')->set('arrivalDate', '2026-07-14')->set('receiveDate', '2026-07-15')
        ->call('saveTransfer')
        ->assertHasNoErrors();

    $transfer = $installment->transfers()->sole();

    expect($transfer->arrival_date->toDateString())->toBe('2026-07-14');
});
