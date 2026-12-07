<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\FundingAgreements;

use App\Enums\ArStatus;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\TransfersTracking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;

/**
 * What needs chasing on funding-agreements/show: late installments, failed,
 * late and stranded transfers, and installment schedule gaps. Nothing else
 * (no reports, donor contact, proposal status or term warnings).
 *
 * Used by funding-agreements/show only. The page provides the #[Computed]
 * agreement() and transfers(); money and journeys come from ReadsAgreementMoney.
 *
 * @property-read DonorProposal $agreement  #[Computed] agreement()
 * @property-read Collection<int, TransfersTracking> $transfers  #[Computed] transfers()
 * @property-read array{budget: float, landed: float, lost: float, gained: float, unrecorded: float, unrecordedCount: int, receivedGross: float, upcoming: float, transit: float, late: float, failed: float, scheduled: float, unscheduled: float, overScheduled: float, stillToCome: float, percent: int, percentLabel: string, foreignCount: int, foreignLandings: array<string, float>, nextDue: CarbonImmutable|null, lateSince: CarbonImmutable|null} $money  #[Computed] money()
 * @property-read list<array{transfer: TransfersTracking, number: int, state: string, foreign: bool, stops: list<array{key: string, label: string, detail: string|null, state: string}>, timing: string|null, timingAlarm: bool, left: float|null}> $journeys  #[Computed] journeys()
 * @property-read array{scheduled: float, unscheduled: float, overScheduled: float, late: list<FundingAgreementInstallment>, lateLeft: float, next: FundingAgreementInstallment|null, counts: array<string, int>} $schedule  #[Computed] schedule()
 */
trait ReadsAgreementAttention
{
    /**
     * What needs chasing on this agreement, most urgent first.
     *
     * @return list<array{key: string, text: string, critical: bool}>
     */
    #[Computed]
    public function attention(): array
    {
        $money = $this->money;
        $currency = $this->agreement->currency->value;
        $items = [];

        // An installment not fully paid by the day after its date is late (financial manager, 2026-11-30).
        foreach ($this->schedule['late'] as $installment) {
            $items[] = [
                'key' => 'installment-late-'.$installment->id,
                'text' => __('funding_agreements.attention_installment_late', [
                    'number' => $installment->sequence,
                    'amount' => number_format($installment->remainingAmount(), 2),
                    'currency' => $installment->currency->value,
                    'date' => $installment->scheduled_date->translatedFormat(__('formats.date')),
                ]),
                'critical' => true,
            ];
        }

        foreach ($this->journeys as $journey) {
            $transfer = $journey['transfer'];

            if ($journey['state'] === 'late' && $transfer->installment_id === null) {
                $items[] = [
                    'key' => 'late-'.$transfer->id,
                    'text' => __('funding_agreements.attention_late', [
                        'amount' => number_format((float) $transfer->payment_amount, 2),
                        'currency' => $transfer->amount_transfered_currency->value,
                        'date' => $transfer->scheduled_date->translatedFormat(__('formats.date')),
                        'late' => $journey['timing'],
                    ]),
                    'critical' => true,
                ];
            }

            if ($journey['state'] === 'failed') {
                $items[] = [
                    'key' => 'failed-'.$transfer->id,
                    'text' => __('funding_agreements.attention_failed', [
                        'amount' => number_format((float) $transfer->payment_amount, 2),
                        'currency' => $transfer->amount_transfered_currency->value,
                    ]),
                    'critical' => true,
                ];
            }

            if ($journey['state'] === 'transit' && $transfer->scheduled_date !== null && $transfer->scheduled_date->lt(CarbonImmutable::today())) {
                $items[] = [
                    'key' => 'transit-'.$transfer->id,
                    'text' => __('funding_agreements.attention_in_transit', [
                        'amount' => number_format((float) $transfer->payment_amount, 2),
                        'currency' => $transfer->amount_transfered_currency->value,
                        'date' => $transfer->transfer_date->translatedFormat(__('formats.date')),
                        'late' => $journey['timing'],
                    ]),
                    'critical' => false,
                ];
            }
        }

        if ($money['unrecordedCount'] > 0) {
            $items[] = [
                'key' => 'net-missing',
                'text' => trans_choice('funding_agreements.attention_net_missing', $money['unrecordedCount'], [
                    'count' => $money['unrecordedCount'],
                    'amount' => number_format($money['unrecorded'], 2),
                    'currency' => $currency,
                ]),
                'critical' => false,
            ];
        }

        $unassigned = $this->transfers
            ->filter(fn (TransfersTracking $transfer): bool => $transfer->account_id === null && $transfer->ar_status !== ArStatus::Failed)
            ->count();

        if ($unassigned > 0) {
            $items[] = [
                'key' => 'no-account',
                'text' => trans_choice('funding_agreements.attention_no_account', $unassigned, ['count' => $unassigned]),
                'critical' => false,
            ];
        }

        if ($this->schedule['unscheduled'] > 0.0) {
            $items[] = [
                'key' => 'unscheduled',
                'text' => __('funding_agreements.attention_unscheduled', ['amount' => number_format($this->schedule['unscheduled'], 2), 'currency' => $currency]),
                'critical' => false,
            ];
        }

        if ($this->schedule['overScheduled'] > 0.0) {
            $items[] = [
                'key' => 'over-scheduled',
                'text' => __('funding_agreements.attention_over_scheduled', ['amount' => number_format($this->schedule['overScheduled'], 2), 'currency' => $currency]),
                'critical' => false,
            ];
        }

        usort($items, fn (array $a, array $b): int => $b['critical'] <=> $a['critical']);

        return $items;
    }
}
