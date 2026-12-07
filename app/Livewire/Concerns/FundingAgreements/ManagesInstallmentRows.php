<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\FundingAgreements;

use App\Actions\FundingAgreements\SaveAgreementInstallments;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * One installment at a time on the agreement page: add, edit and delete,
 * each a small form or a confirmation. Every write goes through
 * SaveAgreementInstallments with the whole schedule renumbered by date, so
 * its rules (currency, amounts, a paid installment is never removed) and its
 * transfer links stay the single source of truth.
 *
 * Used by funding-agreements/show only. The page provides agreementId and
 * forgetReadings().
 *
 * @property int $agreementId
 */
trait ManagesInstallmentRows
{
    public bool $showInstallmentModal = false;

    #[Locked]
    public ?int $editingInstallmentId = null;

    public string $installmentDate = '';

    public string $installmentAmount = '';

    public bool $showInstallmentDeleteModal = false;

    #[Locked]
    public ?int $deletingInstallmentId = null;

    public function openInstallmentCreate(): void
    {
        Gate::authorize('funding-agreements.update');

        $this->resetInstallmentForm();
        $this->showInstallmentModal = true;
    }

    public function openInstallmentEdit(int $installmentId): void
    {
        Gate::authorize('funding-agreements.update');

        $installment = $this->scopedInstallment($installmentId);

        $this->resetInstallmentForm();
        $this->editingInstallmentId = $installment->id;
        $this->installmentDate = $installment->scheduled_date->toDateString();
        $this->installmentAmount = (string) $installment->amount;
        $this->showInstallmentModal = true;
    }

    public function saveInstallment(): void
    {
        Gate::authorize('funding-agreements.update');

        $this->validate([
            'installmentDate' => ['required', 'date_format:Y-m-d'],
            'installmentAmount' => ['required', 'numeric', 'gt:0', 'max:'.SaveAgreementInstallments::MAX_AMOUNT],
        ], [
            'installmentDate.required' => __('funding_agreements.installment_date_invalid'),
            'installmentDate.date_format' => __('funding_agreements.installment_date_invalid'),
            'installmentAmount.*' => __('funding_agreements.installment_amount_invalid'),
        ]);

        $isCreate = $this->editingInstallmentId === null;
        $rows = $this->scheduleRows()
            ->map(fn (array $row): array => $row['id'] === $this->editingInstallmentId
                ? [...$row, 'amount' => $this->installmentAmount, 'scheduled_date' => $this->installmentDate]
                : $row);

        if ($isCreate) {
            $rows->push(['id' => null, 'amount' => $this->installmentAmount, 'scheduled_date' => $this->installmentDate]);
        }

        if (! $this->writeSchedule($rows->all(), 'installmentAmount')) {
            return;
        }

        $this->closeInstallmentModal();

        Flux::toast(variant: 'success', text: $isCreate ? __('funding_agreements.installment_added') : __('funding_agreements.installment_updated'));
    }

    public function closeInstallmentModal(): void
    {
        $this->showInstallmentModal = false;
        $this->resetInstallmentForm();
    }

    public function confirmInstallmentDelete(int $installmentId): void
    {
        Gate::authorize('funding-agreements.update');

        $this->deletingInstallmentId = $this->scopedInstallment($installmentId)->id;
        $this->showInstallmentDeleteModal = true;
    }

    public function deleteInstallment(): void
    {
        Gate::authorize('funding-agreements.update');

        if ($this->deletingInstallmentId === null) {
            return;
        }

        $rows = $this->scheduleRows()->reject(fn (array $row): bool => $row['id'] === $this->deletingInstallmentId);

        $deleted = $this->writeSchedule($rows->all(), null);

        $this->closeInstallmentDeleteModal();

        if ($deleted) {
            Flux::toast(variant: 'success', text: __('funding_agreements.installment_deleted'));
        }
    }

    public function closeInstallmentDeleteModal(): void
    {
        $this->showInstallmentDeleteModal = false;
        $this->deletingInstallmentId = null;
    }

    /**
     * The sequence of the installment waiting for a delete confirmation.
     */
    public function deletingInstallmentNumber(): ?int
    {
        return $this->deletingInstallmentId === null
            ? null
            : FundingAgreementInstallment::query()->whereKey($this->deletingInstallmentId)->value('sequence');
    }

    /**
     * The stored schedule as rows, each keeping its id so its transfers follow it.
     *
     * @return Collection<int, array{id: int|null, amount: string, scheduled_date: string}>
     */
    private function scheduleRows(): Collection
    {
        return FundingAgreementInstallment::query()
            ->where('funding_agreement_id', $this->agreementId)
            ->orderBy('sequence')
            ->get(['id', 'amount', 'scheduled_date'])
            ->map(fn (FundingAgreementInstallment $installment): array => [
                'id' => $installment->id,
                'amount' => (string) $installment->amount,
                'scheduled_date' => $installment->scheduled_date->toDateString(),
            ]);
    }

    /**
     * Save the rows renumbered by date (ties keep their stored order). A
     * refusal lands on $errorField, or in a toast when there is no form.
     *
     * @param  list<array{id: int|null, amount: string, scheduled_date: string}>  $rows
     */
    private function writeSchedule(array $rows, ?string $errorField): bool
    {
        $agreement = DonorProposal::query()->findOrFail($this->agreementId);
        $currency = $agreement->currency->value;

        $ordered = collect($rows)
            ->values()
            ->map(fn (array $row, int $position): array => [...$row, 'position' => $position])
            ->sortBy([['scheduled_date', 'asc'], ['position', 'asc']])
            ->values()
            ->map(fn (array $row, int $index): array => [
                'id' => $row['id'],
                'sequence' => $index + 1,
                'amount' => $row['amount'],
                'currency' => $currency,
                'scheduled_date' => $row['scheduled_date'],
            ])
            ->all();

        try {
            app(SaveAgreementInstallments::class)->handle($agreement, $ordered);
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();

            if ($errorField !== null) {
                $this->addError($errorField, $message);
            } else {
                Flux::toast(variant: 'danger', text: $message);
            }

            return false;
        }

        $this->forgetReadings();

        return true;
    }

    /**
     * An installment by id, only if it belongs to this agreement.
     */
    private function scopedInstallment(int $installmentId): FundingAgreementInstallment
    {
        return FundingAgreementInstallment::query()
            ->where('funding_agreement_id', $this->agreementId)
            ->findOrFail($installmentId);
    }

    private function resetInstallmentForm(): void
    {
        $this->resetValidation();
        $this->editingInstallmentId = null;
        $this->installmentDate = '';
        $this->installmentAmount = '';
    }

    abstract private function forgetReadings(): void;
}
