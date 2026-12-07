<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ArStatus;
use App\Enums\Currency;
use Carbon\CarbonImmutable;
use Database\Factories\FundingAgreementInstallmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One planned payment of a funding agreement's schedule (contracts.md §7).
 *
 * The schedule is the promise; the transfers Finance records against it are
 * what really moved, and one installment may be paid by several of them.
 * Changes are recorded as one activity on the agreement by
 * SaveAgreementInstallments, never per row.
 *
 * @property int $id
 * @property int $funding_agreement_id
 * @property int $sequence
 * @property string $amount
 * @property Currency $currency
 * @property CarbonImmutable $scheduled_date
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['funding_agreement_id', 'sequence', 'amount', 'currency', 'scheduled_date'])]
class FundingAgreementInstallment extends Model
{
    /** @use HasFactory<FundingAgreementInstallmentFactory> */
    use HasFactory;

    /**
     * The agreement this installment belongs to.
     *
     * @return BelongsTo<DonorProposal, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(DonorProposal::class, 'funding_agreement_id');
    }

    /**
     * The transfers Finance recorded as paying this installment.
     *
     * @return HasMany<TransfersTracking, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(TransfersTracking::class, 'installment_id');
    }

    /**
     * What the transfers recorded against this installment sent toward it, in
     * its own currency. Only money that left the donor counts: a transfer with
     * a sent date, or one already received. A failed transfer paid nothing;
     * one sent in another currency cannot be added to this amount and is left
     * out. Reads the loaded `transfers` relation.
     */
    public function paidAmount(): float
    {
        return round((float) $this->transfers
            ->filter(fn (TransfersTracking $transfer): bool => $transfer->ar_status !== ArStatus::Failed
                && ($transfer->transfer_date !== null || $transfer->ar_status === ArStatus::Received)
                && $transfer->amount_transfered_currency === $this->currency)
            ->sum(fn (TransfersTracking $transfer): float => (float) $transfer->payment_amount), 2);
    }

    public function remainingAmount(): float
    {
        return max(0.0, round((float) $this->amount - $this->paidAmount(), 2));
    }

    /**
     * paid, partly_paid, late or waiting. Late is anything not fully paid from
     * the day after its date (financial manager, 2026-11-30), even when part
     * of it already arrived.
     */
    public function status(?CarbonImmutable $today = null): string
    {
        $paid = $this->paidAmount();
        $today ??= CarbonImmutable::today();

        return match (true) {
            $paid >= round((float) $this->amount, 2) => 'paid',
            $this->scheduled_date->lt($today) => 'late',
            $paid > 0.0 => 'partly_paid',
            default => 'waiting',
        };
    }

    /**
     * Not fully paid yet: what was sent toward it, by the same rule as
     * paidAmount() (sent or received, not failed, in its own currency), is
     * below its amount.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function unpaid(Builder $query): void
    {
        $query->whereRaw(
            'funding_agreement_installments.amount > (select coalesce(sum(t.payment_amount), 0) from transfers_tracking t'
            .' where t.installment_id = funding_agreement_installments.id'
            .' and t.amount_transfered_currency = funding_agreement_installments.currency'
            .' and t.ar_status <> ? and (t.transfer_date is not null or t.ar_status = ?))',
            [ArStatus::Failed->value, ArStatus::Received->value],
        );
    }

    /**
     * Late: not fully paid from the day after its date, the same rule as
     * status() (financial manager, 2026-11-30).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function late(Builder $query, ?CarbonImmutable $today = null): void
    {
        $query->unpaid()->whereDate('funding_agreement_installments.scheduled_date', '<', ($today ?? CarbonImmutable::today())->toDateString());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string|class-string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'amount' => 'decimal:2',
            'currency' => Currency::class,
            'scheduled_date' => 'date',
        ];
    }
}
