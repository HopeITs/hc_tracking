<?php

use App\Actions\Transfers\SaveTransfer;
use App\Enums\ArStatus;
use App\Enums\Currency;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\Proposal;
use App\Models\TransfersTracking;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * An agreement on a 2026 proposal with two installments of 1,000 USD.
 *
 * @return array{0: DonorProposal, 1: FundingAgreementInstallment, 2: FundingAgreementInstallment}
 */
function agreementWithTwoInstallments(): array
{
    $proposal = Proposal::factory()->running()->create(['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $agreement = DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => '2000.00', 'currency' => Currency::Usd]);

    $first = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $agreement->id, 'sequence' => 1, 'amount' => '1000.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-03-15']);
    $second = FundingAgreementInstallment::factory()->create(['funding_agreement_id' => $agreement->id, 'sequence' => 2, 'amount' => '1000.00', 'currency' => Currency::Usd, 'scheduled_date' => '2026-09-15']);

    return [$agreement, $first, $second];
}

test('choosing an installment fills the amount, currency and date, and the transfer is saved against it', function () {
    [$agreement, , $second] = agreementWithTwoInstallments();

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->call('openTransferCreate', $agreement->id)
        ->set('transferInstallmentId', (string) $second->id)
        ->assertSet('paymentAmount', '1000.00')
        ->assertSet('transferredCurrency', 'USD')
        ->assertSet('scheduledDate', '2026-09-15')
        ->set('paymentAmount', '950.00')
        ->call('saveTransfer')
        ->assertHasNoErrors();

    expect(TransfersTracking::query()->sole())
        ->installment_id->toBe($second->id)
        ->payment_amount->toBe('950.00');
});

test('a transfer without an installment is refused', function () {
    [$agreement] = agreementWithTwoInstallments();

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->call('openTransferCreate', $agreement->id)
        ->set('paymentAmount', '1000.00')
        ->call('saveTransfer')
        ->assertHasErrors(['transferInstallmentId' => 'required']);

    expect(TransfersTracking::query()->count())->toBe(0);
});

test('an installment of another agreement is refused', function () {
    [$agreement] = agreementWithTwoInstallments();
    [, $foreign] = agreementWithTwoInstallments();

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->call('openTransferCreate', $agreement->id)
        ->set('transferInstallmentId', (string) $foreign->id)
        ->set('paymentAmount', '1000.00')
        ->call('saveTransfer')
        ->assertHasErrors(['transferInstallmentId']);

    expect(TransfersTracking::query()->count())->toBe(0);
});

test('a transfer cannot be saved after its selected installment is removed', function () {
    [$agreement, $installment] = agreementWithTwoInstallments();
    $this->actingAs(userWithRole('Financial'));
    $validatedSelection = ['transferAgreementId' => $agreement->id, 'transferInstallmentId' => $installment->id];
    $installment->delete();

    expect(fn () => app(SaveTransfer::class)->handle(null, $validatedSelection))
        ->toThrow(ValidationException::class, __('transfers.select_the_installment_this_transfer_pays'));

    expect($agreement->transfers()->exists())->toBeFalse();
});

test('a second transfer on a partly paid installment starts from what is left', function () {
    [$agreement, $first] = agreementWithTwoInstallments();
    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $first->id, 'payment_amount' => '600.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => '2026-03-16', 'ar_status' => ArStatus::Pending]);

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->call('openTransferCreate', $agreement->id, $first->id)
        ->assertSet('transferInstallmentId', (string) $first->id)
        ->assertSet('paymentAmount', '400.00')
        ->call('saveTransfer')
        ->assertHasNoErrors();

    expect($first->transfers()->count())->toBe(2);
});

test('an installment is paid, partly paid, late or waiting by the money sent toward it', function () {
    CarbonImmutable::setTestNow('2026-06-01');
    [$agreement, $first, $second] = agreementWithTwoInstallments();

    expect($first->load('transfers')->status())->toBe('late')
        ->and($second->load('transfers')->status())->toBe('waiting');

    // Recorded but not sent yet: nothing has left the donor.
    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $second->id, 'payment_amount' => '400.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => null, 'ar_status' => ArStatus::Pending]);
    expect($second->load('transfers')->status())->toBe('waiting');

    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $second->id, 'payment_amount' => '400.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => '2026-05-30', 'ar_status' => ArStatus::Pending]);
    expect($second->load('transfers')->status())->toBe('partly_paid');

    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $first->id, 'payment_amount' => '1000.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => '2026-05-01', 'ar_status' => ArStatus::Failed]);
    expect($first->load('transfers')->status())->toBe('late');

    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $first->id, 'payment_amount' => '1000.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => '2026-05-02', 'ar_status' => ArStatus::Received, 'net_amount_received' => '990.00', 'receive_date' => '2026-05-05']);
    expect($first->load('transfers')->status())->toBe('paid');
});

test('the agreement page shows the installments table, the transfers table and a late installment', function () {
    CarbonImmutable::setTestNow('2026-06-01');
    [$agreement, $first] = agreementWithTwoInstallments();

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->assertSeeHtml('data-installments')
        ->assertSeeHtml('data-installment="'.$first->id.'" data-installment-status="late"')
        ->assertSeeHtml('data-transfers')
        ->assertSee(__('funding_agreements.attention_installment_late', [
            'number' => 1,
            'amount' => '1,000.00',
            'currency' => 'USD',
            'date' => $first->scheduled_date->translatedFormat(__('formats.date')),
        ]));
});

test('the installments table sorts by date by default, and by amount or date added on request', function () {
    [$agreement, $first, $second] = agreementWithTwoInstallments();
    $second->forceFill(['amount' => '1500.00', 'created_at' => now()->subDay()])->save();

    $page = Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement]);

    expect($page->instance()->sortedInstallments->pluck('id')->all())->toBe([$first->id, $second->id]);

    $page->call('sortInstallmentsBy', 'amount');
    expect($page->instance()->sortedInstallments->pluck('id')->all())->toBe([$second->id, $first->id]);

    $page->call('sortInstallmentsBy', 'added');
    expect($page->instance()->sortedInstallments->pluck('id')->all())->toBe([$second->id, $first->id]);
});

test('the installment list leaves out paid installments, except the one an edited transfer pays', function () {
    [$agreement, $first, $second] = agreementWithTwoInstallments();
    $paying = TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $first->id, 'payment_amount' => '1000.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => '2026-03-16', 'ar_status' => ArStatus::Pending]);

    $page = Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->call('openTransferCreate', $agreement->id);

    expect($page->instance()->installmentOptions->pluck('id')->all())->toBe([$second->id]);

    $page->call('closeTransferModal')->call('openTransferEdit', $paying->id);

    expect($page->instance()->installmentOptions->pluck('id')->all())->toBe([$first->id, $second->id]);
});

test('when every installment is paid the form says so', function () {
    [$agreement, $first, $second] = agreementWithTwoInstallments();
    foreach ([$first, $second] as $installment) {
        TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'installment_id' => $installment->id, 'payment_amount' => '1000.00', 'amount_transfered_currency' => Currency::Usd, 'transfer_date' => '2026-03-16', 'ar_status' => ArStatus::Pending]);
    }

    Livewire::actingAs(userWithRole('Financial'))
        ->test('pages::funding-agreements.show', ['donorProposal' => $agreement])
        ->call('openTransferCreate', $agreement->id)
        ->assertSee(__('transfers.every_installment_of_this_agreement_is_paid'));
});
