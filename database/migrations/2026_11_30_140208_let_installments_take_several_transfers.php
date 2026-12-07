<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Installments are the schedule; transfers are what really moved (user
 * decision 2026-11-30, with the financial manager).
 *
 * One installment may now be paid by several transfers, so `installment_id`
 * loses its unique index and keeps a plain one for the foreign key. The empty
 * "expected transfers" the old generator wrote for every installment are
 * removed only when they still match the untouched placeholder. Generated rows
 * with changes are kept for Finance.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('transfers_tracking', 'transfers_tracking_installment_id_index')) {
            Schema::table('transfers_tracking', function (Blueprint $table): void {
                $table->index('installment_id', 'transfers_tracking_installment_id_index');
            });
        }

        if (Schema::hasIndex('transfers_tracking', 'transfers_tracking_installment_id_unique')) {
            Schema::table('transfers_tracking', function (Blueprint $table): void {
                $table->dropUnique('transfers_tracking_installment_id_unique');
            });
        }

        DB::transaction(function (): void {
            $this->removeUntouchedPlaceholders();
            $this->linkUnmatchedTransfers();
        });
    }

    private function removeUntouchedPlaceholders(): void
    {
        DB::table('transfers_tracking')
            ->where('source', 'auto')
            ->where('ar_status', 'pending')
            ->whereNull('account_id')
            ->where('fees', 0)
            ->where('exchange_rate', 1)
            ->whereNull('transfer_date')
            ->whereNull('arrival_date')
            ->whereNull('receive_date')
            ->whereNull('amount_received')
            ->whereNull('net_amount_received')
            ->whereColumn('updated_at', 'created_at')
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('funding_agreement_installments as installment')
                    ->whereColumn('installment.id', 'transfers_tracking.installment_id')
                    ->whereColumn('installment.funding_agreement_id', 'transfers_tracking.donor_proposal_id')
                    ->whereColumn('installment.amount', 'transfers_tracking.payment_amount')
                    ->whereColumn('installment.scheduled_date', 'transfers_tracking.scheduled_date')
                    ->whereColumn('installment.currency', 'transfers_tracking.amount_transfered_currency')
                    ->whereColumn('installment.currency', 'transfers_tracking.fees_currency')
                    ->whereColumn('installment.currency', 'transfers_tracking.amount_received_currency');
            })
            ->delete();
    }

    /**
     * A transfer recorded before installments existed is linked only when one
     * installment of its agreement has exactly its amount and currency; among
     * several, use the uniquely closest date. If the match is ambiguous or an
     * installment already has a transfer, Finance can choose the link.
     */
    private function linkUnmatchedTransfers(): void
    {
        $installments = DB::table('funding_agreement_installments')
            ->get(['id', 'funding_agreement_id', 'amount', 'currency', 'scheduled_date'])
            ->groupBy('funding_agreement_id');

        $taken = DB::table('transfers_tracking')
            ->whereNotNull('installment_id')
            ->distinct()
            ->pluck('installment_id')
            ->flip();

        DB::table('transfers_tracking')
            ->whereNull('installment_id')
            ->select(['id', 'donor_proposal_id', 'payment_amount', 'amount_transfered_currency', 'scheduled_date', 'transfer_date'])
            ->lazyById()
            ->each(function (object $transfer) use ($installments, $taken): void {
                $date = $transfer->scheduled_date ?? $transfer->transfer_date;
                $distance = fn (object $installment): int => $date === null ? 0 : abs(strtotime($installment->scheduled_date) - strtotime($date));

                $matches = ($installments[$transfer->donor_proposal_id] ?? collect())
                    ->filter(fn (object $installment): bool => $installment->currency === $transfer->amount_transfered_currency
                        && $installment->amount === $transfer->payment_amount)
                    ->sortBy($distance)
                    ->values();

                $match = $matches->first();
                $next = $matches->get(1);

                if ($match === null || $taken->has($match->id) || ($next !== null && $distance($match) === $distance($next))) {
                    return;
                }

                $taken->put($match->id, true);
                DB::table('transfers_tracking')->where('id', $transfer->id)->update(['installment_id' => $match->id]);
            });
    }

    /**
     * The removed placeholders are not restored. The unique index only comes
     * back while every installment still has at most one transfer.
     */
    public function down(): void
    {
        Schema::table('transfers_tracking', function (Blueprint $table): void {
            $table->unique('installment_id', 'transfers_tracking_installment_id_unique');
        });

        Schema::table('transfers_tracking', function (Blueprint $table): void {
            $table->dropIndex('transfers_tracking_installment_id_index');
        });
    }
};
