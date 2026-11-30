<?php

declare(strict_types=1);

namespace App\Actions\FundingAgreements;

use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\TransfersTracking;
use App\Notifications\ActivityRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Replace an agreement's installment schedule (contracts.md §6, D-31).
 *
 * The schedule is matched to what is stored by `sequence`. A new sequence adds
 * an installment; a sequence that is gone is removed, unless a transfer was
 * already recorded against it. A date outside the proposal term, or a total
 * that differs from the budget, is a warning the form shows, never a refusal
 * (financial manager, 2026-11-30).
 */
final class SaveAgreementInstallments
{
    /** funding_agreement_installments.amount is DECIMAL(14,2). */
    public const MAX_AMOUNT = 999999999999.99;

    /** Added to a kept row's sequence while the schedule is renumbered, clear of the unique pair. */
    private const SEQUENCE_PARKING = 30000;

    /**
     * A row carrying the `id` of a stored installment updates that installment
     * wherever it now sits, so the transfers recorded against it follow it; a
     * row with a null `id` is new. When no row carries an `id` key at all, the
     * schedule is matched by `sequence` instead.
     *
     * @param  list<array{id?: int|string|null, sequence: int, amount: string, currency: string, scheduled_date: string}>  $installments
     *
     * @throws ValidationException
     */
    public function handle(DonorProposal $agreement, array $installments): void
    {
        Gate::authorize('funding-agreements.update');

        DB::transaction(function () use ($agreement, $installments): void {
            $locked = DonorProposal::query()
                ->lockForUpdate()
                ->findOrFail($agreement->id);

            $rows = $this->validated($locked, $installments);
            $stored = $locked->installments()->lockForUpdate()->get();
            $matchesById = collect($installments)->contains(fn (array $row): bool => array_key_exists('id', $row));

            /** @var array<int, FundingAgreementInstallment|null> $claimed */
            $claimed = [];
            $keptIds = [];

            foreach ($rows as $sequence => $row) {
                $match = $matchesById
                    ? ($row['id'] === null ? null : $stored->firstWhere('id', $row['id']))
                    : $stored->firstWhere('sequence', $sequence);

                if (($matchesById && $row['id'] !== null && $match === null) || ($match !== null && isset($keptIds[$match->id]))) {
                    throw ValidationException::withMessages(['installments' => __('funding_agreements.installment_sequence_invalid')]);
                }

                $claimed[$sequence] = $match;

                if ($match !== null) {
                    $keptIds[$match->id] = true;
                }
            }

            $removed = $stored->reject(fn (FundingAgreementInstallment $installment): bool => isset($keptIds[$installment->id]));

            $this->guardRemovals($removed);

            foreach ($removed as $installment) {
                $installment->delete();
            }

            // Park every kept row first, so moving one into a sequence another
            // still holds never trips the (agreement, sequence) unique pair.
            foreach (array_filter($claimed) as $installment) {
                $installment->forceFill(['sequence' => $installment->sequence + self::SEQUENCE_PARKING])->save();
            }

            foreach ($rows as $sequence => $row) {
                $installment = $claimed[$sequence] ?? new FundingAgreementInstallment(['funding_agreement_id' => $locked->id]);
                $installment->fill([
                    'sequence' => $sequence,
                    'amount' => $row['amount'],
                    'currency' => $row['currency'],
                    'scheduled_date' => $row['scheduled_date'],
                ])->save();
            }

            app(ActivityRecorder::class)->record($locked, 'donor_proposal.updated', [], ['field' => 'installments', 'count' => count($rows)], notify: false);
        });
    }

    /**
     * The sum of the rows' amounts to two decimals.
     *
     * @param  list<array{amount?: mixed}>  $installments
     */
    public static function sumOf(array $installments): string
    {
        $cents = 0;

        foreach ($installments as $row) {
            $cents += (int) round((float) ($row['amount'] ?? 0) * 100);
        }

        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Whether the rows add up to something other than the budget: a warning
     * the user confirms, never a block.
     *
     * @param  list<array{amount?: mixed}>  $installments
     */
    public static function sumDiffersFromBudget(string $budget, array $installments): bool
    {
        return (int) round((float) $budget * 100) !== (int) round((float) self::sumOf($installments) * 100);
    }

    /**
     * Every rule of the schedule, applied before anything is written.
     *
     * @param  list<array<string, mixed>>  $installments
     * @return array<int, array{id: int|null, amount: string, currency: string, scheduled_date: string}> sequence => columns
     *
     * @throws ValidationException
     */
    private function validated(DonorProposal $agreement, array $installments): array
    {
        if ($installments === []) {
            throw ValidationException::withMessages(['installments' => __('funding_agreements.installments_required')]);
        }

        $errors = [];
        $rows = [];

        foreach ($installments as $index => $input) {
            if ((int) ($input['sequence'] ?? 0) !== $index + 1) {
                $errors['installments'] = __('funding_agreements.installment_sequence_invalid');
            }

            $amount = $input['amount'] ?? '';

            if (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > self::MAX_AMOUNT) {
                $errors["installments.{$index}.amount"] = __('funding_agreements.installment_amount_invalid');
            }

            if (($input['currency'] ?? null) !== $agreement->currency->value) {
                $errors["installments.{$index}.currency"] = __('funding_agreements.installment_currency_mismatch');
            }

            $date = $this->parseDate($input['scheduled_date'] ?? null);

            if ($date === null) {
                $errors["installments.{$index}.scheduled_date"] = __('funding_agreements.installment_date_invalid');
            }

            $rows[$index + 1] = [
                'id' => isset($input['id']) && $input['id'] !== '' ? (int) $input['id'] : null,
                'amount' => is_numeric($amount) ? number_format((float) $amount, 2, '.', '') : '0.00',
                'currency' => (string) ($input['currency'] ?? ''),
                'scheduled_date' => $date?->toDateString() ?? '',
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        return $date === null || $date->toDateString() !== $value ? null : $date;
    }

    /**
     * An installment that a transfer already pays cannot be removed.
     *
     * @param  Collection<int, FundingAgreementInstallment>  $removed
     *
     * @throws ValidationException
     */
    private function guardRemovals(Collection $removed): void
    {
        if ($removed->isEmpty()) {
            return;
        }

        $paidInstallments = TransfersTracking::query()
            ->whereIn('installment_id', $removed->pluck('id'))
            ->lockForUpdate()
            ->pluck('installment_id')
            ->flip();
        $blocked = $removed->first(fn (FundingAgreementInstallment $installment): bool => $paidInstallments->has($installment->id));

        if ($blocked !== null) {
            throw ValidationException::withMessages([
                'installments' => __('funding_agreements.installment_has_transfer_data', ['sequence' => $blocked->sequence]),
            ]);
        }
    }
}
