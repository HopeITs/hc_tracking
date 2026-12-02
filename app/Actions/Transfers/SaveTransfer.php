<?php

declare(strict_types=1);

namespace App\Actions\Transfers;

use App\Models\DonorProposal;
use App\Models\TransfersTracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Record a new transfer or update an existing one from already-validated
 * input. Every transfer pays one installment of its agreement.
 */
class SaveTransfer
{
    /**
     * @param  array<string, mixed>  $validated  keyed by the transfer form's property names
     */
    public function handle(?TransfersTracking $existing, array $validated): TransfersTracking
    {
        Gate::authorize($existing === null ? 'transfers.create' : 'transfers.update');

        return DB::transaction(function () use ($existing, $validated): TransfersTracking {
            // Use the same agreement lock as SaveAgreementInstallments while validating the link and saving.
            $agreement = DonorProposal::query()->lockForUpdate()->findOrFail((int) $validated['transferAgreementId']);
            $installmentId = (int) ($validated['transferInstallmentId'] ?? 0);

            if ($agreement->installments()->lockForUpdate()->find($installmentId, ['id']) === null) {
                throw ValidationException::withMessages([
                    'transferInstallmentId' => __('transfers.select_the_installment_this_transfer_pays'),
                ]);
            }

            $transfer = $existing === null
                ? new TransfersTracking
                : TransfersTracking::query()
                    ->where('donor_proposal_id', $existing->donor_proposal_id)
                    ->lockForUpdate()
                    ->findOrFail($existing->id);

            $transfer->fill([
                'donor_proposal_id' => $agreement->id,
                'account_id' => $validated['transferAccountId'] === '' || $validated['transferAccountId'] === null
                    ? null
                    : (int) $validated['transferAccountId'],
                'installment_id' => $installmentId,
                'payment_amount' => $validated['paymentAmount'],
                'amount_transfered_currency' => $validated['transferredCurrency'],
                'scheduled_date' => $validated['scheduledDate'] === '' ? null : $validated['scheduledDate'],
                'transfer_date' => $validated['transferDate'] === '' ? null : $validated['transferDate'],
                'arrival_date' => ($validated['arrivalDate'] ?? '') === '' ? null : $validated['arrivalDate'],
                'fees' => $validated['fees'],
                'fees_currency' => $validated['feesCurrency'],
                'amount_received' => $validated['amountReceived'] === '' ? null : $validated['amountReceived'],
                'exchange_rate' => $validated['exchangeRate'],
                'net_amount_received' => $validated['netAmountReceived'] === '' ? null : $validated['netAmountReceived'],
                'amount_received_currency' => $validated['receivedCurrency'],
                'receive_date' => $validated['receiveDate'] === '' ? null : $validated['receiveDate'],
                'ar_status' => $validated['transferArStatus'],
            ])->save();

            return $transfer;
        });
    }
}
